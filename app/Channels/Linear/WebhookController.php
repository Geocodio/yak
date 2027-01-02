<?php

namespace App\Channels\Linear;

use App\Channels\RepositoryEntryReply;
use App\DataTransferObjects\LinearIssueSnapshot;
use App\Enums\CoOwnerRequestStatus;
use App\Enums\NotificationType;
use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Facades\Telemetry;
use App\Http\Concerns\RecordsWebhookTelemetry;
use App\Http\Concerns\VerifiesWebhookSignature;
use App\Http\Controllers\Controller;
use App\Jobs\Projects\FollowLinearProjectJob;
use App\Jobs\Projects\SyncLinearProjectJob;
use App\Jobs\ResearchYakJob;
use App\Jobs\RunYakJob;
use App\Jobs\SendEarlyWarningJob;
use App\Jobs\SendNotificationJob;
use App\Jobs\Webhooks\ProcessWebhookJob;
use App\Models\LinearOauthConnection;
use App\Models\PendingSteeringMessage;
use App\Models\TaskAttachment;
use App\Models\Thread;
use App\Models\ThreadLinearIssue;
use App\Models\User;
use App\Models\YakTask;
use App\Services\AgentJobDispatcher;
use App\Services\Automations\Events\LinearEventSource;
use App\Services\ClarificationAnswerSubmitter;
use App\Services\ClarificationMessage;
use App\Services\CoOwner\CoOwnerDecisionException;
use App\Services\CoOwner\CoOwnerDecisions;
use App\Services\FollowUpTaskFactory;
use App\Services\Linear\LinearIssueSync;
use App\Services\Linear\ThreadLinearIssues;
use App\Services\RepoClarificationResolver;
use App\Services\RepoDetector;
use App\Services\ResponsiblePersonResolver;
use App\Services\TaskLogger;
use App\Services\Tasks\StoppedTaskReplies;
use App\Services\Threads\PublicRepos\PublicRepoSentence;
use App\Services\Threads\ThreadLiveQuestions;
use App\Services\YakPersonality;
use App\Support\ChannelCard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class WebhookController extends Controller
{
    use RecordsWebhookTelemetry;
    use VerifiesWebhookSignature;

    private const float REPLY_IMAGE_BUDGET_SECONDS = 3.0;

    public function __invoke(Request $request): JsonResponse
    {
        $this->verifyWebhookSignature(
            $request,
            (string) config('yak.channels.linear.webhook_secret'),
            'Linear-Signature',
            prefix: '',
        );

        $event = (string) $request->header('Linear-Event', '');
        $action = (string) $request->input('action', '');

        return $this->recordWebhook(
            'linear',
            $action !== '' ? "{$event}.{$action}" : $event,
            fn (): JsonResponse => $this->route($request, $event),
        );
    }

    private function route(Request $request, string $event): JsonResponse
    {
        // Replay protection: reject stale events when Linear includes a timestamp.
        $timestampMs = $request->input('webhookTimestamp');
        if ($timestampMs !== null && abs(now()->getTimestampMs() - (int) $timestampMs) > 60_000) {
            return response()->json(['ok' => true, 'skipped' => 'stale webhook']);
        }

        // Idempotency: skip a delivery we've already processed (Linear retries).
        $deliveryId = (string) $request->header('Linear-Delivery', '');
        if ($deliveryId !== '' && ! Cache::add("linear-delivery:{$deliveryId}", true, now()->addMinutes(10))) {
            return response()->json(['ok' => true, 'skipped' => 'duplicate delivery']);
        }

        if ($event === 'Issue') {
            if ($this->resolveConnection($request) === null) {
                return response()->json(['ok' => true, 'recorded' => false]);
            }

            FollowLinearProjectJob::dispatchForWebhook($request);

            return response()->json(['ok' => true, 'recorded' => app(LinearEventSource::class)->issue($request)]);
        }

        if ($event === 'Project') {
            return response()->json(['ok' => true, 'queued' => $this->resolveConnection($request) !== null && SyncLinearProjectJob::dispatchForWebhook($request)]);
        }

        if (! in_array($event, ['InboxNotificationEvent', 'AgentSessionEvent'], true)) {
            return response()->json(['ok' => true, 'skipped' => "unhandled event: {$event}"]);
        }

        if ($event === 'AgentSessionEvent' && $this->resolveConnection($request) === null) {
            return response()->json(['ok' => true, 'skipped' => 'no connection for workspace']);
        }

        // Replying, reading the issue and classifying the request call Linear and the model; the job does them.
        $action = (string) $request->input('action', '');
        $sessionId = (string) $request->input('agentSession.id', $request->input('notification.issueId', ''));

        ProcessWebhookJob::dispatch(
            self::class,
            'processEvent',
            $request->all(),
            [$event],
            $sessionId === '' ? null : "linear-session:{$sessionId}",
            ['channel' => 'linear', 'event' => $action !== '' ? "{$event}.{$action}" : $event],
        );

        return response()->json(['ok' => true, 'queued' => true]);
    }

    public function processEvent(Request $request, string $event): JsonResponse
    {
        if ($event === 'InboxNotificationEvent') {
            return $this->handleInboxNotification($request);
        }

        return match ((string) $request->input('action')) {
            'created' => $this->handleCreated($request),
            'prompted' => $this->handlePrompted($request),
            default => response()->json(['ok' => true]),
        };
    }

    /**
     * Resolve the OAuth connection this webhook belongs to via the
     * workspace id Linear stamps on every payload.
     */
    private function resolveConnection(Request $request): ?LinearOauthConnection
    {
        $workspaceId = (string) $request->input('organizationId', '');
        if ($workspaceId === '') {
            return null;
        }

        return LinearOauthConnection::activeForWorkspace($workspaceId);
    }

    /**
     * Handle Linear's InboxNotificationEvent webhook.
     *
     * - issueUnassignedFromYou → cancel any in-flight task for that issue.
     * - Reaction types (e.g. issueEmojiReaction) → acknowledge, no action needed.
     * - All other inbox types → ignore.
     *
     * Defensive throughout: missing or unexpected fields silently return ok.
     *
     * TODO: confirm InboxNotificationEvent payload shape against a real Linear delivery.
     */
    private function handleInboxNotification(Request $request): JsonResponse
    {
        if ($this->resolveConnection($request) === null) {
            return response()->json(['ok' => true]);
        }

        $type = (string) $request->input('notification.type', '');
        $issueId = (string) $request->input('notification.issue.id', '');

        // Unassignment: stop any in-flight work on that issue.
        if (str_contains(strtolower($type), 'unassign') && $issueId !== '') {
            // Reject ids that contain LIKE metacharacters (%, _) or other
            // characters outside the Linear id alphabet. This blocks wildcard
            // injection: a payload with issueId='%' would otherwise broaden
            // the LIKE match to every in-flight Linear task and cancel them all.
            if (! preg_match('/^[A-Za-z0-9_-]+$/', $issueId)) {
                return response()->json(['ok' => true]);
            }

            $cancellable = [
                TaskStatus::Pending,
                TaskStatus::Running,
                TaskStatus::AwaitingCi,
                TaskStatus::AwaitingClarification,
                TaskStatus::Retrying,
                TaskStatus::AwaitingCoOwner,
            ];

            // Escape LIKE metacharacters as defense-in-depth (the regex above
            // already rejects '%', but this keeps the query correct if the
            // allowlist ever widens). Linear issue ids are globally-unique UUIDs,
            // so cross-workspace task collisions are not practical; a per-workspace
            // DB filter would require a schema change (YakTask has no workspace_id
            // column). The resolveConnection() guard above already ensures only
            // events from connected workspaces reach this point.
            $escaped = addcslashes($issueId, '%_\\');

            $tasks = YakTask::where('source', 'linear')
                ->where('context', 'like', '%' . $escaped . '%')
                ->get()
                ->filter(function (YakTask $t) use ($cancellable, $issueId): bool {
                    /** @var TaskStatus $status */
                    $status = $t->status;

                    // The LIKE also finds a task whose title or description only quotes the issue id.
                    return in_array($status, $cancellable, strict: true)
                        && app(NotificationDriver::class)->resolveLinearIssueId($t) === $issueId;
                });

            foreach ($tasks as $task) {
                $this->cancelForStop($task);
                TaskLogger::info($task, 'Cancelled — unassigned from the Linear issue');
                Telemetry::feature('linear.unassigned_cancel', [], task: $task);

                $sessionId = (string) $task->linear_agent_session_id;
                if ($sessionId !== '') {
                    app(NotificationDriver::class)->postAgentActivity(
                        $sessionId,
                        type: 'response',
                        body: 'Stopped — I was unassigned from this issue.',
                    );
                    app(NotificationDriver::class)->syncSessionPlan($task);
                }

                $this->notifyStarterOfOutsideCancel($task, $request, 'Stopped: I was unassigned from this issue in Linear.');
            }

            return response()->json(['ok' => true]);
        }

        // Reactions and other inbox types: acknowledge, no action needed.
        return response()->json(['ok' => true]);
    }

    /**
     * Handle the delegation of a Linear issue to Yak: create the task,
     * post a synchronous acknowledgement activity (Linear's 10-second
     * SLA), then dispatch the run job.
     */
    private function handleCreated(Request $request): JsonResponse
    {
        $description = app(InputDriver::class)->parse($request);

        $hasActiveTask = YakTask::where('source', 'linear')
            ->where('external_id', $description->externalId)
            ->whereIn('status', TaskStatus::activeValues())
            ->exists();

        if ($hasActiveTask) {
            return response()->json(['ok' => true]);
        }

        $starter = User::findByEmail($description->metadata['creator_email'] ?? null);

        if ($starter === null) {
            return $this->refuseUnknownPerson((string) ($description->metadata['linear_agent_session_id'] ?? ''));
        }

        $detection = app(RepoDetector::class)->detect($description, $starter);
        $refusal = RepositoryEntryReply::refusalFor($starter, $detection);

        if ($refusal !== null) {
            app(NotificationDriver::class)->postAgentActivity(
                (string) ($description->metadata['linear_agent_session_id'] ?? ''),
                type: 'response',
                body: $refusal->plain(),
            );

            return response()->json(['ok' => true, 'skipped' => 'repository_refused']);
        }

        $repoSlug = $detection->resolved ? $detection->firstRepository()->slug : Thread::UNKNOWN_REPOSITORY;

        /** @var list<string> $repoOptions */
        $repoOptions = $detection->needsClarification
            ? $detection->options->pluck('slug')->values()->all()
            : [];

        $assignee = ($description->metadata['assignee_email'] ?? null) !== null
            ? User::findByEmail($description->metadata['assignee_email'])
            : null;

        $task = YakTask::create([
            'source' => 'linear',
            'repo' => $repoSlug,
            'external_id' => $description->externalId,
            'external_url' => $description->metadata['linear_issue_url'] ?? null,
            'channel_card' => ChannelCard::linearIssue(
                (string) ($description->metadata['linear_issue_identifier'] ?? ''),
                (string) ($description->metadata['title'] ?? ''),
                (string) ($description->metadata['linear_issue_url'] ?? ''),
            ),
            'description' => $description->body,
            'mode' => $description->metadata['mode'] ?? 'fix',
            'linear_agent_session_id' => $description->metadata['linear_agent_session_id'] ?? null,
            'author_name' => $description->metadata['creator_name'] ?? null,
            'responsible_name' => app(ResponsiblePersonResolver::class)->resolve(
                $description->metadata['assignee_name'] ?? null,
                $description->metadata['creator_name'] ?? null,
                $repoSlug,
            ),
            'started_by_user_id' => $starter->id,
            'author_user_id' => $starter->id,
            'responsible_user_id' => app(ResponsiblePersonResolver::class)->resolveUser($assignee, $starter, $repoSlug)?->id,
            ...($detection->needsClarification ? [
                'status' => TaskStatus::AwaitingClarification,
                'clarification_options' => $repoOptions,
                ...YakTask::clarificationDeadlines(),
            ] : []),
            'context' => json_encode([
                'title' => $description->metadata['title'] ?? '',
                'description' => $description->metadata['description'] ?? '',
                'linear_issue_id' => $description->metadata['linear_issue_id'] ?? '',
                'linear_issue_identifier' => $description->metadata['linear_issue_identifier'] ?? '',
                'linear_issue_url' => $description->metadata['linear_issue_url'] ?? '',
                'linear_agent_session_id' => $description->metadata['linear_agent_session_id'] ?? '',
                'linear_creator_id' => $description->metadata['creator_id'] ?? '',
                'linear_images' => $description->metadata['images'] ?? [],
            ]),
        ]);

        TaskLogger::info($task, 'Task created', ['source' => 'linear', 'repo' => $repoSlug]);

        $this->linkStartingIssue($task, $description->metadata);

        if ($detection->needsClarification) {
            return $this->askWhichRepo($task, $repoOptions);
        }

        // Post synchronously so Linear sees an activity well within the
        // 10-second SLA from `created`. Run the personality agent with
        // a 2-second timeout so the bot sounds like Yak from the first
        // message — on timeout or API error we fall back to the static
        // template, which still keeps the voice consistent with later
        // async messages. Skip the async ack dispatch since we've
        // already posted one sync.
        $ackMessage = YakPersonality::generateWithTimeout(
            NotificationType::Acknowledgment,
            "Issue: {$description->body}",
            timeoutSeconds: 2,
        );
        app(NotificationDriver::class)
            ->sendToSession((string) $task->linear_agent_session_id, $task, NotificationType::Acknowledgment, PublicRepoSentence::appendTo($ackMessage, PublicRepoSentence::for($task)));
        app(NotificationDriver::class)->setSessionDashboardUrl($task);

        app(LinearIssueSync::class)->workStarted($task);

        $this->dispatchAgentJob($task);
        SendEarlyWarningJob::dispatch($task);

        return response()->json(['ok' => true]);
    }

    /**
     * Records the issue that started the thread as the thread's first linked ticket.
     *
     * @param  array<string, mixed>  $metadata
     */
    private function linkStartingIssue(YakTask $task, array $metadata): void
    {
        $thread = $task->thread_id === null ? null : Thread::query()->withoutGlobalScopes()->find($task->thread_id);

        if ($thread === null || empty($metadata['linear_issue_id'])) {
            return;
        }

        app(ThreadLinearIssues::class)->link($thread, new LinearIssueSnapshot(
            id: (string) $metadata['linear_issue_id'],
            identifier: (string) ($metadata['linear_issue_identifier'] ?? ''),
            title: (string) ($metadata['title'] ?? ''),
            url: (string) ($metadata['linear_issue_url'] ?? ''),
        ), 'started_thread', $task->startedBy, $task->linear_agent_session_id);
    }

    /**
     * The person who wrote a prompt: `agentActivity.user` in Linear's agent session payload, with a top-level
     * `actor` as a fallback. The session creator may be another person and is never used.
     *
     * @return array<string, mixed>|null
     */
    private function promptSender(Request $request): ?array
    {
        $sender = $request->input('agentActivity.user') ?? $request->input('actor');

        return is_array($sender) && $sender !== [] ? $sender : null;
    }

    /**
     * Only people with a Yak account start or steer work. Linear's agent
     * session gets one sentence that says how to get access.
     */
    private function refuseUnknownPerson(string $sessionId): JsonResponse
    {
        app(NotificationDriver::class)->postAgentActivity(
            $sessionId,
            type: 'response',
            body: 'I only work for people with a Yak account. Sign in to Yak once with the same email address you use in Linear, then try again.',
        );

        return response()->json(['ok' => true, 'skipped' => 'person has no yak account']);
    }

    /**
     * Routing could not pick a repo. Posts the question synchronously
     * (Linear's 10-second SLA) as an elicitation with a numbered list, since
     * Linear has no buttons, and leaves the agent undispatched until the
     * user replies.
     *
     * @param  list<string>  $repoOptions
     */
    private function askWhichRepo(YakTask $task, array $repoOptions): JsonResponse
    {
        TaskLogger::info($task, 'Awaiting repo clarification', ['source' => 'linear', 'options' => $repoOptions]);

        $question = "I couldn't tell which repo this belongs in. Which repo should I work in? Reply with a number:\n" . RepoClarificationResolver::numberedList($repoOptions);

        $driver = app(NotificationDriver::class);
        $driver->send($task, NotificationType::Clarification, $question);
        $driver->setSessionDashboardUrl($task);

        SendNotificationJob::dispatch($task, NotificationType::Clarification, $question, directMessagesOnly: true);

        Telemetry::feature('repo_clarification', ['options' => count($repoOptions)], task: $task);

        return response()->json(['ok' => true, 'handled' => 'repo_clarification']);
    }

    /**
     * Tell the person who delegated the issue when someone else stopped the
     * work. Linear already shows the stop, so only direct messages go out.
     * An actor Yak cannot identify sends nothing, since it may be the
     * creator.
     */
    private function notifyStarterOfOutsideCancel(YakTask $task, Request $request, string $message): void
    {
        $actor = $this->promptSender($request) ?? $request->input('notification.actor');
        $actorId = is_array($actor) ? (string) ($actor['id'] ?? '') : '';

        $context = json_decode((string) $task->context, true);
        $creatorId = is_array($context) ? (string) ($context['linear_creator_id'] ?? '') : '';

        if ($actorId === '' || $creatorId === '' || $actorId === $creatorId) {
            return;
        }

        $actingUser = is_array($actor) && is_string($actor['email'] ?? null)
            ? User::findByEmail($actor['email'])
            : null;

        SendNotificationJob::dispatch($task, NotificationType::Cancelled, $message, actingUser: $actingUser, directMessagesOnly: true);
    }

    /**
     * The task a thread works on now, for the thread whose linked ticket owns this agent session.
     */
    private function headTaskOfSession(string $sessionId): ?YakTask
    {
        $row = ThreadLinearIssue::query()->where('agent_session_id', $sessionId)->first();

        return $row?->threadOrFail()->tasks()->withoutGlobalScopes()->latest('id')->first();
    }

    /**
     * Whether the person may steer the task's thread. A task without a thread falls back to its repository.
     */
    private function mayDrive(User $actor, YakTask $task): bool
    {
        return RepositoryEntryReply::mayReply($actor, $task);
    }

    /**
     * Dispatch the right agent job for the task's mode. Research tasks
     * go through ResearchYakJob (no code changes; answers, reports or tool actions); every
     * other mode goes through RunYakJob (writes code, pushes a branch,
     * waits on CI).
     */
    private function dispatchAgentJob(YakTask $task): void
    {
        $dispatcher = app(AgentJobDispatcher::class);

        if ($task->mode === TaskMode::Research) {
            $dispatcher->dispatch($task, ResearchYakJob::class);

            return;
        }

        $dispatcher->dispatch($task, RunYakJob::class);
    }

    /**
     * A stop ends the task. A held change goes through the co-owner
     * decisions so its request, branch and messages are closed too.
     */
    private function cancelForStop(YakTask $task): void
    {
        if ($task->status === TaskStatus::AwaitingCoOwner) {
            try {
                app(CoOwnerDecisions::class)->withdrawForStop($task);

                return;
            } catch (CoOwnerDecisionException) {
                // A decision landed first; only a task still held is cancelled here.
                if ($task->refresh()->status !== TaskStatus::AwaitingCoOwner
                    || $task->coOwnerRequests()->where('status', CoOwnerRequestStatus::Approved)->exists()) {
                    return;
                }
            }
        }

        $task->update(['status' => TaskStatus::Cancelled, 'completed_at' => now()]);
    }

    /**
     * Handle follow-up messages inside an existing agent session. Routes
     * the prompt to the correct handler based on task state:
     *
     * - stop signal → cancel the task
     * - AwaitingClarification on a repo choice → resolve the repo and start the agent
     * - AwaitingClarification with one pending question → submit the reply as its answer
     * - AwaitingClarification with several questions → link to the dashboard form
     * - open PR or finished research → create a chained follow-up via FollowUpTaskFactory
     * - running before a PR exists → queue the message as a steer for the run
     * - merged/closed → post a polite decline
     * - unknown session → no-op (200 OK)
     *
     * Always posts an immediate thought ack within the 10-second SLA.
     */
    private function handlePrompted(Request $request): JsonResponse
    {
        $sessionId = (string) $request->input('agentSession.id', '');

        if ($sessionId === '') {
            return response()->json(['ok' => true]);
        }

        $sender = $this->promptSender($request);
        $actor = User::findByEmail($sender['email'] ?? null);

        if ($actor === null) {
            return $this->refuseUnknownPerson($sessionId);
        }

        $task = $this->headTaskOfSession($sessionId);

        if ($task === null) {
            // A thread the ticket started before tickets were linked has no row yet: the starting task links it now.
            $task = YakTask::where('linear_agent_session_id', $sessionId)->latest()->first();

            if ($task !== null) {
                $this->linkStartingIssue($task, (array) json_decode((string) $task->context, true));
                $task = $this->headTaskOfSession($sessionId) ?? $task;
            }
        }

        if ($task === null) {
            app(NotificationDriver::class)->postAgentActivity(
                $sessionId,
                type: 'response',
                body: "I can't find the task behind this session. Delegate the issue to me again and I'll start fresh.",
            );

            return response()->json(['ok' => true]);
        }

        if (! $this->mayDrive($actor, $task)) {
            app(NotificationDriver::class)->postAgentActivity(
                $sessionId,
                type: 'response',
                body: "You don't have access to this thread in Yak, so I can't take instructions from you here. Ask someone on the thread to add you.",
            );

            return response()->json(['ok' => true, 'skipped' => 'no thread access']);
        }

        // Immediate ack within the 10-second SLA — use same personality
        // call as handleCreated (2-second timeout, falls back to template).
        $ackMessage = YakPersonality::generateWithTimeout(
            NotificationType::Acknowledgment,
            'Follow-up received',
            timeoutSeconds: 2,
        );
        app(NotificationDriver::class)->postAgentActivity($sessionId, type: 'thought', body: $ackMessage);

        /** @var TaskStatus $status */
        $status = $task->status;

        // Read the message body from either the nested content shape
        // (agentActivity.content.body) or the flat shape (agentActivity.body).
        $message = (string) ($request->input('agentActivity.content.body')
            ?? $request->input('agentActivity.body')
            ?? '');
        $signal = (string) ($request->input('agentActivity.signal') ?? '');

        if ($signal === 'stop') {
            $cancellable = [
                TaskStatus::Pending,
                TaskStatus::Running,
                TaskStatus::AwaitingCi,
                TaskStatus::AwaitingClarification,
                TaskStatus::Retrying,
                TaskStatus::AwaitingCoOwner,
            ];

            if (in_array($status, $cancellable, strict: true)) {
                $this->cancelForStop($task);
                $this->notifyStarterOfOutsideCancel($task, $request, 'Stopped: someone stopped this session in Linear.');
            }

            app(NotificationDriver::class)->postAgentActivity($sessionId, type: 'response', body: 'Stopped.');
            app(NotificationDriver::class)->syncSessionPlan($task);
            Telemetry::feature('linear.stop', ['was_active' => in_array($status, $cancellable, strict: true)], task: $task);

            return response()->json(['ok' => true, 'handled' => 'stop']);
        }

        $images = app(IssueImages::class);
        $parsedMessage = $images->extract($message);
        $message = $parsedMessage['text'];

        if ($status === TaskStatus::AwaitingClarification && RepoClarificationResolver::awaitingRepoChoice($task)) {
            RepoClarificationResolver::resolve($task, $message, announcesPublicRepo: false, picker: $actor);

            $task->refresh();

            if ($task->repo !== 'unknown') {
                SendNotificationJob::dispatch($task, NotificationType::Progress, "Working in {$task->repo} now.", personalize: false, publicRepoSentence: PublicRepoSentence::for($task));
            }

            return response()->json(['ok' => true, 'handled' => 'repo_clarification_reply']);
        }

        $isHeldBack = false;

        if ($status === TaskStatus::AwaitingClarification) {
            if (! ClarificationMessage::acceptsReply($task)) {
                app(NotificationDriver::class)->postAgentActivity($sessionId, type: 'elicitation', body: ClarificationMessage::pointToForm($task));

                return response()->json(['ok' => true, 'handled' => 'clarification_form_link']);
            }

            if (app(ClarificationAnswerSubmitter::class)->submitReply($task, $message, (string) ($sender['name'] ?? 'Linear user'), 'linear', $actor) || ThreadLiveQuestions::mayReachClaude($task, $actor, 'linear')) {
                return response()->json(['ok' => true, 'handled' => 'clarification_reply']);
            }

            // A held step keeps the reply from Claude for now, so it waits in the queue like any other message.
            $isHeldBack = true;
        }

        if (! $isHeldBack && $task->acceptsFollowUp()) {
            $stored = $images->store($message, $parsedMessage['images'], budgetSeconds: self::REPLY_IMAGE_BUDGET_SECONDS);
            app(FollowUpTaskFactory::class)->create($task, $stored['text'], 'linear', authorName: ($sender['name'] ?? null), attachments: $stored['attachments'], replier: $actor, channelCard: ChannelCard::linear($task, ($sender['avatarUrl'] ?? null)));
            TaskAttachment::discard($stored['attachments']);

            return response()->json(['ok' => true, 'handled' => 'follow_up']);
        }

        if ($isHeldBack || in_array($status, [TaskStatus::Running, TaskStatus::AwaitingCi, TaskStatus::Retrying], strict: true)) {
            $stored = $images->store($message, $parsedMessage['images'], budgetSeconds: self::REPLY_IMAGE_BUDGET_SECONDS);
            $steering = PendingSteeringMessage::queueFor($task, $stored['text'], 'linear', authorName: ($sender['name'] ?? null), authorUserId: $actor->id, channelCard: ChannelCard::linear($task, ($sender['avatarUrl'] ?? null)));
            $stored['attachments']->each(fn (TaskAttachment $attachment) => $attachment->update(['pending_steering_message_id' => $steering->id]));
            TaskLogger::info($task, 'Steering reply queued (mid-run)');

            return response()->json(['ok' => true, 'handled' => 'steering']);
        }

        if ($task->pr_url === null) {
            app(NotificationDriver::class)->postAgentActivity(
                $sessionId,
                type: 'response',
                body: app(StoppedTaskReplies::class)->handle($task, $message, 'linear', authorName: ($sender['name'] ?? null), authorUserId: $actor->id, channelCard: ChannelCard::linear($task, ($sender['avatarUrl'] ?? null))),
            );

            return response()->json(['ok' => true, 'handled' => 'stopped_task_reply']);
        }

        app(NotificationDriver::class)->postAgentActivity(
            $sessionId,
            type: 'response',
            body: "This PR is already merged or closed — mention me in a fresh issue and I'll pick it up.",
        );

        Telemetry::feature('follow_up_declined', ['reason' => 'pr_closed'], task: $task, source: 'linear');

        return response()->json(['ok' => true, 'skipped' => 'pr_closed']);
    }
}
