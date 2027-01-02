<?php

namespace App\Channels\Slack;

use App\Channels\RepositoryEntryReply;
use App\DataTransferObjects\TaskDescription;
use App\Enums\NotificationType;
use App\Enums\SlackReplyVerdict;
use App\Enums\TaskMode;
use App\Facades\Telemetry;
use App\Http\Concerns\RecordsWebhookTelemetry;
use App\Http\Concerns\VerifiesWebhookSignature;
use App\Http\Controllers\Controller;
use App\Jobs\ResearchYakJob;
use App\Jobs\RunYakJob;
use App\Jobs\SendEarlyWarningJob;
use App\Jobs\SendNotificationJob;
use App\Jobs\Webhooks\ProcessWebhookJob;
use App\Models\PendingSteeringMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\AgentJobDispatcher;
use App\Services\ClarificationAnswerSubmitter;
use App\Services\ClarificationMessage;
use App\Services\CoOwner\SlackUserResolver;
use App\Services\FollowUpTaskFactory;
use App\Services\RepoClarificationResolver;
use App\Services\RepoDetector;
use App\Services\ResponsiblePersonResolver;
use App\Services\TaskLogger;
use App\Services\Tasks\OpenWork;
use App\Services\Tasks\StoppedTaskReplies;
use App\Services\Threads\PublicRepos\PublicRepoSentence;
use App\Services\Threads\ThreadLiveQuestions;
use App\Support\ChannelCard;
use App\Support\Docs;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class WebhookController extends Controller
{
    use RecordsWebhookTelemetry;
    use VerifiesWebhookSignature;

    public function __invoke(Request $request): JsonResponse
    {
        $this->verifySlackSignature($request);

        // URL verification challenge
        if ($request->input('type') === 'url_verification') {
            return response()->json(['challenge' => $request->input('challenge')]);
        }

        /** @var array{type?: string, bot_id?: string, subtype?: string, channel?: string, channel_type?: string, thread_ts?: string, ts?: string, text?: string, user?: string, team?: string, user_team?: string, source_team?: string} $event */
        $event = $request->input('event', []);

        return $this->recordWebhook(
            'slack',
            (string) ($event['type'] ?? 'unknown'),
            fn (): JsonResponse => $this->route($request, $event),
        );
    }

    /**
     * @param  array{type?: string, bot_id?: string, subtype?: string, channel?: string, channel_type?: string, thread_ts?: string, ts?: string, text?: string, user?: string, team?: string, user_team?: string, source_team?: string}  $event
     */
    private function route(Request $request, array $event): JsonResponse
    {
        // Ignore bot messages to prevent loops
        if (isset($event['bot_id']) || ($event['subtype'] ?? null) === 'bot_message') {
            return response()->json(['ok' => true, 'skipped' => 'bot_message']);
        }

        // Deduplicate Slack event retries using the event_id
        $eventId = $request->input('event_id', '');
        if ($eventId !== '' && ! Cache::add("slack-event:{$eventId}", true, 300)) {
            return response()->json(['ok' => true, 'skipped' => 'duplicate']);
        }

        if (! in_array($event['type'] ?? null, ['app_mention', 'message', 'app_home_opened'], true)) {
            return response()->json(['ok' => true]);
        }

        // Replies in one thread never run at the same time; a waiting one is retried every two seconds, so the order is not guaranteed.
        $threadKey = ($event['channel'] ?? '') . ':' . ($event['thread_ts'] ?? $event['ts'] ?? '');

        ProcessWebhookJob::dispatch(
            self::class,
            'processEvent',
            $request->all(),
            [],
            "slack-thread:{$threadKey}",
            ['channel' => 'slack', 'event' => $event['type']],
        );

        return response()->json(['ok' => true, 'queued' => true]);
    }

    /**
     * The part of an event that asks Slack who the sender is, posts replies and reactions, and checks whether a
     * reply is for Yak.
     */
    public function processEvent(Request $request): JsonResponse
    {
        /** @var array{type?: string, bot_id?: string, subtype?: string, channel?: string, channel_type?: string, thread_ts?: string, ts?: string, text?: string, user?: string, team?: string, user_team?: string, source_team?: string} $event */
        $event = $request->input('event', []);

        if (! $this->isFromWorkspaceMember($event)) {
            Log::channel('yak')->info('Ignored Slack event from a guest or a user outside the workspace', [
                'type' => $event['type'] ?? null,
                'user_id' => $event['user'] ?? null,
            ]);

            return response()->json(['ok' => true, 'skipped' => 'not_workspace_member']);
        }

        return match ($event['type'] ?? null) {
            'app_mention' => $this->handleMention($request),
            'message' => $this->isNewDirectMessage($event)
                ? $this->handleMention($request)
                : $this->handleThreadReply($request, $event),
            'app_home_opened' => $this->handleAppHomeOpened($event),
            default => response()->json(['ok' => true]),
        };
    }

    /**
     * Verify Slack's signature format: v0=hmac(secret, "v0:{timestamp}:{body}").
     */
    private function verifySlackSignature(Request $request): void
    {
        $timestamp = $request->header('X-Slack-Request-Timestamp', '');
        $basestring = "v0:{$timestamp}:{$request->getContent()}";

        $this->verifyWebhookSignature(
            $request,
            (string) config('yak.channels.slack.signing_secret'),
            'X-Slack-Signature',
            prefix: 'v0=',
            payload: $basestring,
        );
    }

    /**
     * A top-level message a user sends in their DM with Yak. Slack sends
     * these as `message.im` events, not `app_mention`, so they start a
     * task the same way a mention does. Replies inside a DM thread carry
     * `thread_ts` and edits or deletions carry a `subtype`, so both stay
     * on the thread reply path.
     *
     * @param  array{channel_type?: string, subtype?: string, thread_ts?: string}  $event
     */
    private function isNewDirectMessage(array $event): bool
    {
        return ($event['channel_type'] ?? null) === 'im'
            && ! isset($event['thread_ts'])
            && ! isset($event['subtype']);
    }

    /**
     * Only full members of the workspace trigger Yak. Guests and Slack
     * Connect users from other organizations are ignored whether they
     * mention it, reply in a thread, DM it, or open its App Home.
     *
     * @param  array{type?: string, user?: string, team?: string, user_team?: string, source_team?: string}  $event
     */
    private function isFromWorkspaceMember(array $event): bool
    {
        if (! in_array($event['type'] ?? null, ['app_mention', 'message', 'app_home_opened'], true)) {
            return true;
        }

        return app(SenderPolicy::class)->isAllowed(
            (string) ($event['user'] ?? ''),
            (string) ($event['team'] ?? ''),
            (string) ($event['user_team'] ?? ''),
            (string) ($event['source_team'] ?? ''),
        );
    }

    /**
     * Handle an @yak app_mention event, or a new direct message to Yak.
     */
    private function handleMention(Request $request): JsonResponse
    {
        /** @var array<string, mixed> $event */
        $event = $request->input('event', []);

        return $this->handleAddressed($request, $event, (new InputDriver)->parse($request));
    }

    /**
     * A message addressed to Yak: help, a stop, more work for what the thread already holds, or a new request.
     *
     * @param  array<string, mixed>  $event
     */
    private function handleAddressed(Request $request, array $event, TaskDescription $description): JsonResponse
    {
        // Intercept help queries (`@yak`, `@yak help`, `@yak ?`) before
        // creating a task — post a capabilities card instead and exit.
        if (HelpCard::isHelpQuery($description->withoutRepository()->body)) {
            $this->postHelpCard(
                channel: (string) ($description->metadata['slack_channel'] ?? ''),
                threadTs: (string) ($description->metadata['slack_thread_ts'] ?? ''),
            );

            Telemetry::feature('help_card', source: 'slack');

            return response()->json(['ok' => true, 'handled' => 'help_card']);
        }

        $mentionChannel = (string) ($description->metadata['slack_channel'] ?? '');
        $mentionThreadTs = (string) ($description->metadata['slack_thread_ts'] ?? '');
        $mentionTs = (string) ($description->metadata['slack_message_ts'] ?? '');
        $tasks = $this->tasksIn($mentionChannel, $mentionThreadTs);

        if ($tasks->isNotEmpty()) {
            if (! $this->mayReplyIn($tasks, $event['user'] ?? null)) {
                // They spoke to Yak by name, so silence would read as a fault.
                $speaker = $this->slackUser(is_string($event['user'] ?? null) ? $event['user'] : null);
                $reason = $tasks->map(fn (YakTask $task): ?string => RepositoryEntryReply::toReply($speaker, $task))->filter()->first();

                if ($reason !== null) {
                    $this->postThreadReply($mentionChannel, $mentionThreadTs, $reason);
                }

                return response()->json(['ok' => true, 'skipped' => 'no_access']);
            }

            $gate = app(ReplyGate::class);

            if ($gate->verdict($request, $event, $tasks) === SlackReplyVerdict::Stop) {
                return $this->stopThread($mentionChannel, $mentionThreadTs, $mentionTs);
            }

            $gate->lift($mentionChannel, $mentionThreadTs);
            $work = $this->openWork($mentionChannel, $mentionThreadTs, isAddressed: true);

            if ($work !== null && ! $this->startsNewRequest($work, $description)) {
                return $this->continueWork($work, $request, $event);
            }
        }

        $sender = $this->slackUser($description->metadata['slack_user_id'] ?? null);
        $detection = (new RepoDetector)->detect($description, $sender);
        $refusal = RepositoryEntryReply::refusalFor($sender, $detection);

        if ($refusal !== null) {
            $this->postThreadReply($mentionChannel, $mentionThreadTs, $refusal->slack());
            Telemetry::feature('repository_refused', ['entry' => $refusal->entry->value], source: 'slack');

            return response()->json(['ok' => true, 'skipped' => 'repository_refused']);
        }

        $description = $detection->isNamed ? $description->withoutRepository() : $description;
        $authorName = UserNameResolver::resolve($description->metadata['slack_user_id'] ?? null);
        $starterId = $sender?->id;
        $channelCard = ChannelCard::slack($mentionChannel, $mentionTs, $mentionThreadTs, $description->metadata['slack_user_id'] ?? null);

        // Multi-repo: create one task per repo
        if ($detection->isMultiRepo()) {
            foreach ($detection->repositories as $repo) {
                $task = YakTask::create([
                    'source' => 'slack',
                    'repo' => $repo->slug,
                    'external_id' => $description->externalId . '-' . $repo->slug,
                    'description' => $description->body,
                    'mode' => $description->metadata['mode'] ?? 'fix',
                    'slack_channel' => $description->metadata['slack_channel'],
                    'slack_thread_ts' => $description->metadata['slack_thread_ts'],
                    'slack_user_id' => $description->metadata['slack_user_id'] ?? null,
                    'author_name' => $authorName,
                    'started_by_user_id' => $starterId,
                    'author_user_id' => $starterId,
                    'responsible_name' => app(ResponsiblePersonResolver::class)->resolve(null, $authorName, $repo->slug),
                    'slack_message_ts' => $description->metadata['slack_message_ts'] ?? null,
                    'channel_card' => $channelCard,
                ]);

                TaskLogger::info($task, 'Task created', ['source' => 'slack', 'repo' => $repo->slug]);
                $this->dispatchAgentJob($task);
            }

            $repoList = $detection->repositories->pluck('slug')->implode(', ');
            $dummyTask = YakTask::where('source', 'slack')
                ->where('slack_channel', $description->metadata['slack_channel'])
                ->where('slack_thread_ts', $description->metadata['slack_thread_ts'])
                ->first();

            if ($dummyTask !== null) {
                SendNotificationJob::dispatch($dummyTask, NotificationType::Acknowledgment, "Working across repos: {$repoList}", publicRepoSentence: PublicRepoSentence::for($dummyTask, array_values(array_map(fn ($repository): string => $repository->slug, $detection->repositories->all()))));
            }

            Telemetry::feature('multi_repo_task', ['repos' => $detection->repositories->count()], source: 'slack');

            return response()->json(['ok' => true, 'handled' => 'multi_repo_tasks']);
        }

        // Low-confidence: needs clarification
        if ($detection->needsClarification) {
            $repoOptions = $detection->options->pluck('slug')->values()->all();

            $task = YakTask::create([
                'source' => 'slack',
                'repo' => 'unknown',
                'external_id' => $description->externalId,
                'description' => $description->body,
                'mode' => $description->metadata['mode'] ?? 'fix',
                'status' => 'awaiting_clarification',
                'slack_channel' => $description->metadata['slack_channel'],
                'slack_thread_ts' => $description->metadata['slack_thread_ts'],
                'slack_user_id' => $description->metadata['slack_user_id'] ?? null,
                'author_name' => $authorName,
                'started_by_user_id' => $starterId,
                'author_user_id' => $starterId,
                'responsible_name' => app(ResponsiblePersonResolver::class)->resolve(null, $authorName, 'unknown'),
                'slack_message_ts' => $description->metadata['slack_message_ts'] ?? null,
                'channel_card' => $channelCard,
                'clarification_options' => $repoOptions,
                ...YakTask::clarificationDeadlines(),
            ]);

            TaskLogger::info($task, 'Task created — awaiting repo clarification', ['source' => 'slack', 'options' => $repoOptions]);
            SendNotificationJob::dispatch($task, NotificationType::Clarification, 'Which repo should I work in?', personalize: false);

            Telemetry::feature('repo_clarification', ['options' => count($repoOptions)], task: $task);

            return response()->json(['ok' => true, 'handled' => 'repo_clarification']);
        }

        // Single resolved repo or unresolved
        $repoSlug = $detection->resolved
            ? $detection->firstRepository()->slug
            : ($description->repository ?? 'unknown');

        $task = YakTask::create([
            'source' => 'slack',
            'repo' => $repoSlug,
            'external_id' => $description->externalId,
            'description' => $description->body,
            'mode' => $description->metadata['mode'] ?? 'fix',
            'slack_channel' => $description->metadata['slack_channel'],
            'slack_thread_ts' => $description->metadata['slack_thread_ts'],
            'slack_user_id' => $description->metadata['slack_user_id'] ?? null,
            'author_name' => $authorName,
            'started_by_user_id' => $starterId,
            'author_user_id' => $starterId,
            'responsible_name' => app(ResponsiblePersonResolver::class)->resolve(null, $authorName, $repoSlug),
            'slack_message_ts' => $description->metadata['slack_message_ts'] ?? null,
            'channel_card' => $channelCard,
        ]);

        TaskLogger::info($task, 'Task created', ['source' => 'slack', 'repo' => $repoSlug]);
        SendNotificationJob::dispatch($task, NotificationType::Acknowledgment, "Task: {$task->description}", publicRepoSentence: PublicRepoSentence::for($task));

        $this->dispatchAgentJob($task);
        SendEarlyWarningJob::dispatch($task);

        return response()->json(['ok' => true, 'handled' => 'task_created', 'task_id' => $task->id]);
    }

    /**
     * Handle `app_home_opened` — fires whenever a user opens Yak's App
     * Home tab. We DM the user a welcome card the first time they do
     * so, then mark them as seen via UserTracker so the in-channel
     * first-timer block doesn't fire on top of it later.
     *
     * @param  array{user?: string, tab?: string}  $event
     */
    private function handleAppHomeOpened(array $event): JsonResponse
    {
        $userId = (string) ($event['user'] ?? '');

        if ($userId === '' || ! UserTracker::markSeen($userId)) {
            return response()->json(['ok' => true, 'skipped' => 'already_welcomed']);
        }

        $this->postWelcomeDm($userId);

        return response()->json(['ok' => true, 'handled' => 'welcome_dm']);
    }

    private function postWelcomeDm(string $userId): void
    {
        $token = (string) config('yak.channels.slack.bot_token');

        if ($token === '') {
            return;
        }

        $docsUrl = Docs::url('home');
        $channelsUrl = Docs::url('channels.slack');
        $dashboardUrl = rtrim((string) config('app.url'), '/');

        Http::withToken($token)
            ->post('https://slack.com/api/chat.postMessage', [
                'channel' => $userId,
                'text' => "Hi — I'm Yak. I turn Slack messages and Linear issues into reviewable pull requests.",
                'blocks' => [
                    [
                        'type' => 'section',
                        'text' => [
                            'type' => 'mrkdwn',
                            'text' => "*Hi — I'm Yak.* 🐃 I turn Slack messages and Linear issues into reviewable pull requests.",
                        ],
                    ],
                    [
                        'type' => 'section',
                        'text' => [
                            'type' => 'mrkdwn',
                            'text' => "*Try it:* mention me in any channel I'm in.\n"
                                . "• `@yak fix the login bug on staging`\n"
                                . "• `@yak in my-repo: add a unit test for UserService`\n"
                                . '• `@yak research: how does the payments webhook flow work?`',
                        ],
                    ],
                    [
                        'type' => 'actions',
                        'elements' => [
                            [
                                'type' => 'button',
                                'text' => ['type' => 'plain_text', 'text' => 'Open dashboard'],
                                'url' => $dashboardUrl,
                                'style' => 'primary',
                            ],
                            [
                                'type' => 'button',
                                'text' => ['type' => 'plain_text', 'text' => 'Slack guide'],
                                'url' => $channelsUrl,
                            ],
                            [
                                'type' => 'button',
                                'text' => ['type' => 'plain_text', 'text' => 'Full docs'],
                                'url' => $docsUrl,
                            ],
                        ],
                    ],
                ],
            ]);
    }

    private function postThreadReply(string $channel, string $threadTs, string $text): void
    {
        $token = (string) config('yak.channels.slack.bot_token');

        if ($token === '' || $channel === '' || $threadTs === '') {
            return;
        }

        Http::withToken($token)->post('https://slack.com/api/chat.postMessage', ['channel' => $channel, 'thread_ts' => $threadTs, 'text' => $text]);
    }

    /**
     * Whether the sender may take part in what Yak does in the thread. Somebody who cannot see it neither steers nor stops
     * it, and gets no answer that says it exists.
     *
     * @param  Collection<int, YakTask>  $tasks
     */
    private function mayReplyIn(Collection $tasks, mixed $slackUserId): bool
    {
        $replier = $this->slackUser(is_string($slackUserId) ? $slackUserId : null);

        return $tasks->every(fn (YakTask $task): bool => RepositoryEntryReply::mayReply($replier, $task));
    }

    private function postHelpCard(string $channel, string $threadTs): void
    {
        $token = (string) config('yak.channels.slack.bot_token');

        if ($token === '' || $channel === '' || $threadTs === '') {
            return;
        }

        Http::withToken($token)
            ->post('https://slack.com/api/chat.postMessage', [
                'channel' => $channel,
                'thread_ts' => $threadTs,
                'text' => HelpCard::fallbackText(),
                'blocks' => HelpCard::blocks(),
            ]);
    }

    /**
     * Mark a message with a reaction (:eyes: for a queued steering reply) so the
     * person who wrote it can see Yak picked it up. Best-effort: the reply is already saved, so a Slack outage
     * must not fail the delivery. The timeout keeps a slow Slack below the time limit of the job.
     */
    private function reactToReply(string $channel, string $messageTs, string $emoji = 'eyes'): void
    {
        $token = (string) config('yak.channels.slack.bot_token');

        if ($token === '' || $messageTs === '') {
            return;
        }

        try {
            Http::withToken($token)
                ->timeout(5)
                ->post('https://slack.com/api/reactions.add', [
                    'channel' => $channel,
                    'timestamp' => $messageTs,
                    'name' => $emoji,
                ]);
        } catch (ConnectionException $exception) {
            Log::channel('yak')->warning('Slack reaction could not be added', ['channel' => $channel, 'error' => $exception->getMessage()]);
        }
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
     * Handle a reply in a thread. In a thread with Yak work, a reply for Yak continues that work, a reply that stops
     * Yak ends it, and any other reply is kept as a comment.
     *
     * @param  array<string, mixed>  $event
     */
    private function handleThreadReply(Request $request, array $event): JsonResponse
    {
        $channel = (string) ($event['channel'] ?? '');
        $threadTs = (string) ($event['thread_ts'] ?? '');
        $gate = app(ReplyGate::class);

        if ($channel === '' || $threadTs === '' || trim((string) ($event['text'] ?? '')) === '') {
            return response()->json(['ok' => true]);
        }

        $isAddressed = $gate->isAddressed($event);

        // A message that mentions Yak also arrives as an app mention, which handles it.
        if (! $isAddressed && $gate->mentionsYak($request, (string) $event['text'])) {
            return response()->json(['ok' => true, 'skipped' => 'handled_as_mention']);
        }

        $tasks = $this->tasksIn($channel, $threadTs);

        if ($tasks->isEmpty()) {
            return response()->json(['ok' => true]);
        }

        if ($isAddressed) {
            return $this->handleAddressed($request, $event, (new InputDriver)->parse($request));
        }

        if (! $this->mayReplyIn($tasks, $event['user'] ?? null)) {
            return response()->json(['ok' => true, 'skipped' => 'no_access']);
        }

        return match ($gate->verdict($request, $event, $tasks)) {
            SlackReplyVerdict::Stop => $this->stopThread($channel, $threadTs, (string) ($event['ts'] ?? '')),
            SlackReplyVerdict::Silent => $this->keepAsComment($gate, $event, $tasks),
            SlackReplyVerdict::Respond => $this->continueWork($this->openWork($channel, $threadTs, isAddressed: false), $request, $event),
        };
    }

    /**
     * @return Collection<int, YakTask>
     */
    private function tasksIn(string $channel, string $threadTs): Collection
    {
        if ($channel === '' || $threadTs === '') {
            return new Collection;
        }

        return YakTask::query()->where('slack_channel', $channel)->where('slack_thread_ts', $threadTs)->get();
    }

    /**
     * @return array{kind: string, task: YakTask}|null
     */
    private function openWork(string $channel, string $threadTs, bool $isAddressed): ?array
    {
        if ($channel === '' || $threadTs === '') {
            return null;
        }

        return app(OpenWork::class)->find(fn (): Builder => YakTask::query()->where('slack_channel', $channel)->where('slack_thread_ts', $threadTs), $isAddressed);
    }

    /**
     * @param  array<string, mixed>  $event
     * @param  Collection<int, YakTask>  $tasks
     */
    private function keepAsComment(ReplyGate $gate, array $event, Collection $tasks): JsonResponse
    {
        $gate->keepAsComment($event, $tasks);

        return response()->json(['ok' => true, 'skipped' => 'not_for_yak']);
    }

    /**
     * Ends the thread's work, mutes its replies and acknowledges with one reaction on the message. No text is posted.
     */
    private function stopThread(string $channel, string $threadTs, string $messageTs): JsonResponse
    {
        app(ThreadStop::class)->stop($channel, $threadTs);
        app(ReplyGate::class)->mute($channel, $threadTs);
        $this->reactToReply($channel, $messageTs, 'white_check_mark');

        return response()->json(['ok' => true, 'handled' => 'stop']);
    }

    /**
     * Whether an addressed message starts a new request instead of continuing the work it found: it names another
     * repository, or it asks for a code change where only a research report can be followed up.
     *
     * @param  array{kind: string, task: YakTask}  $work
     */
    private function startsNewRequest(array $work, TaskDescription $description): bool
    {
        return OpenWork::namesOtherRepository($work['task'], $description->repository, $this->slackUser($description->metadata['slack_user_id'] ?? null))
            || ($work['kind'] === OpenWork::RESEARCH && ($description->metadata['mode'] ?? null) === TaskMode::Fix->value);
    }

    /**
     * Continues the work a thread reply is for: answers the open question, follows up on a held change, an open PR or
     * a research report, queues behind a running task, or retries a stopped one.
     *
     * @param  array{kind: string, task: YakTask}|null  $work
     * @param  array<string, mixed>  $event
     */
    private function continueWork(?array $work, Request $request, array $event): JsonResponse
    {
        if ($work === null) {
            return response()->json(['ok' => true]);
        }

        $task = $work['task'];
        $userId = $event['user'] ?? null;
        $authorName = UserNameResolver::resolve((string) $userId);
        $replier = $this->slackUser($userId);
        ['text' => $text, 'card' => $card] = $this->slackReply($request, $event);

        if ($work['kind'] === OpenWork::CLARIFICATION) {
            $replyText = app(ReplyGate::class)->withoutYakMention($request, (string) ($event['text'] ?? ''));
            TaskLogger::info($task, 'Clarification received');

            if (RepoClarificationResolver::awaitingRepoChoice($task)) {
                RepoClarificationResolver::resolve($task, $replyText, picker: $replier);
            } elseif (ClarificationMessage::acceptsReply($task)) {
                $isAnswered = app(ClarificationAnswerSubmitter::class)->submitReply($task, $replyText, $authorName ?? 'Slack user', 'slack', $replier);

                // A held step keeps the reply from Claude for now, so it waits in the queue like any other message.
                if (! $isAnswered && ! ThreadLiveQuestions::mayReachClaude($task, $replier, 'slack')) {
                    PendingSteeringMessage::queueFor($task, $text, 'slack', authorName: $authorName, authorUserId: $replier?->id, channelCard: $card);
                    $this->reactToReply((string) ($event['channel'] ?? ''), (string) ($event['ts'] ?? ''));
                }
            } else {
                SendNotificationJob::dispatch($task, NotificationType::Clarification, ClarificationMessage::pointToForm($task), personalize: false);
            }

            return response()->json(['ok' => true, 'handled' => 'clarification_reply']);
        }

        if ($work['kind'] === OpenWork::OPEN_PULL_REQUEST && ! $task->prIsOpen()) {
            SendNotificationJob::dispatch($task, NotificationType::Error, "This PR is already merged or closed — start a new request and I'll pick it up.");

            Telemetry::feature('follow_up_declined', ['reason' => 'pr_closed'], task: $task, source: 'slack');

            return response()->json(['ok' => true, 'skipped' => 'pr_closed']);
        }

        if ($work['kind'] === OpenWork::ACTIVE) {
            PendingSteeringMessage::queueFor($task, $text, 'slack', authorName: $authorName, authorUserId: $replier?->id, channelCard: $card);
            TaskLogger::info($task, 'Steering reply queued (mid-run)');
            $this->reactToReply((string) ($event['channel'] ?? ''), (string) ($event['ts'] ?? ''));

            return response()->json(['ok' => true, 'handled' => 'steering']);
        }

        if ($work['kind'] === OpenWork::STOPPED) {
            return $this->replyToStoppedTask($task, $text, $userId, $card);
        }

        TaskLogger::info($task, match ($work['kind']) {
            OpenWork::HELD => 'Follow-up received via Slack thread while held for a co-owner',
            OpenWork::RESEARCH => 'Research follow-up received via Slack thread',
            default => 'Follow-up received via Slack thread',
        });
        app(FollowUpTaskFactory::class)->create($task, $text, 'slack', authorName: $authorName, slackFollowUpUserId: $userId, replier: $replier, channelCard: $card);

        return response()->json(['ok' => true, 'handled' => 'follow_up']);
    }

    /**
     * A thread reply's text as Markdown without the mention of Yak, and the card the thread shows around it.
     *
     * @param  array<string, mixed>  $event
     * @return array{text: string, card: array<string, mixed>}
     */
    private function slackReply(Request $request, array $event): array
    {
        $markup = SlackMarkup::toMarkdown(app(ReplyGate::class)->withoutYakMention($request, (string) ($event['text'] ?? '')));
        $threadTs = $event['thread_ts'] ?? $event['ts'] ?? null;
        $userId = $event['user'] ?? null;

        return [
            'text' => $markup['text'],
            'card' => ChannelCard::slack((string) ($event['channel'] ?? ''), (string) ($event['ts'] ?? ''), is_string($threadTs) ? $threadTs : null, is_string($userId) ? $userId : null, $markup['mentions']),
        ];
    }

    /**
     * The Yak user behind a Slack user id, or null for someone outside Yak.
     */
    private function slackUser(?string $slackUserId): ?User
    {
        return $slackUserId === null || $slackUserId === '' ? null : app(SlackUserResolver::class)->userFor($slackUserId);
    }

    /**
     * @param  array<string, mixed>|null  $channelCard
     */
    private function replyToStoppedTask(YakTask $task, string $text, ?string $userId, ?array $channelCard = null): JsonResponse
    {
        $reply = app(StoppedTaskReplies::class)->handle($task, $text, 'slack', UserNameResolver::resolve((string) $userId), authorUserId: $this->slackUser($userId)?->id, channelCard: $channelCard);
        SendNotificationJob::dispatch($task, NotificationType::Progress, $reply, personalize: false);

        return response()->json(['ok' => true, 'handled' => 'stopped_task_reply']);
    }
}
