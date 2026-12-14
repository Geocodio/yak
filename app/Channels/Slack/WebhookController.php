<?php

namespace App\Channels\Slack;

use App\Enums\NotificationType;
use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Facades\Telemetry;
use App\Http\Concerns\RecordsWebhookTelemetry;
use App\Http\Concerns\VerifiesWebhookSignature;
use App\Http\Controllers\Controller;
use App\Jobs\ResearchYakJob;
use App\Jobs\RunYakJob;
use App\Jobs\SendEarlyWarningJob;
use App\Jobs\SendNotificationJob;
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
use App\Services\Tasks\StoppedTaskReplies;
use App\Services\Threads\PublicRepos\PublicRepoSentence;
use App\Support\ChannelCard;
use App\Support\Docs;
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
                : $this->handleThreadReply($event),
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
     * Handle an @yak app_mention event — create a task and dispatch RunYakJob.
     */
    private function handleMention(Request $request): JsonResponse
    {
        $driver = new InputDriver;
        $description = $driver->parse($request);

        // Intercept help queries (`@yak`, `@yak help`, `@yak ?`) before
        // creating a task — post a capabilities card instead and exit.
        if (HelpCard::isHelpQuery($description->body)) {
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

        if ($this->wasHandledAsStoppedReply($mentionChannel, $mentionTs)) {
            return response()->json(['ok' => true, 'skipped' => 'handled_as_stopped_reply']);
        }

        $stoppedTask = $this->stoppedTaskInThread($mentionChannel, $mentionThreadTs);

        // A task whose co-owner request lapsed is not retried by a mention; the mention starts a new run.
        if ($stoppedTask !== null && ! $stoppedTask->coOwnerRequests()->exists() && trim($description->body) !== '') {
            return $this->replyToStoppedTask($stoppedTask, $description->body, $mentionChannel, $mentionTs, $description->metadata['slack_user_id'] ?? null, ChannelCard::slack($mentionChannel, $mentionTs, $mentionThreadTs, $description->metadata['slack_user_id'] ?? null));
        }

        $detector = new RepoDetector;
        $detection = $detector->detect($description);
        $authorName = UserNameResolver::resolve($description->metadata['slack_user_id'] ?? null);
        $starterId = $this->slackUser($description->metadata['slack_user_id'] ?? null)?->id;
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
                SendNotificationJob::dispatch($dummyTask, NotificationType::Acknowledgment, "Working across repos: {$repoList}", publicRepoSentence: self::slackSentence(PublicRepoSentence::for($dummyTask, array_values(array_map(fn ($repository): string => $repository->slug, $detection->repositories->all())))));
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
        SendNotificationJob::dispatch($task, NotificationType::Acknowledgment, "Task: {$task->description}", publicRepoSentence: self::slackSentence(PublicRepoSentence::for($task)));

        $this->dispatchAgentJob($task);
        SendEarlyWarningJob::dispatch($task);

        return response()->json(['ok' => true, 'handled' => 'task_created', 'task_id' => $task->id]);
    }

    private static function slackSentence(?string $sentence): ?string
    {
        return $sentence === null ? null : SlackText::escape($sentence);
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
     * Mark a queued steering reply with :eyes: so the person who wrote it
     * can see Yak picked it up. Best-effort, like the status reactions.
     */
    private function reactToReply(string $channel, string $messageTs): void
    {
        $token = (string) config('yak.channels.slack.bot_token');

        if ($token === '' || $messageTs === '') {
            return;
        }

        Http::withToken($token)
            ->post('https://slack.com/api/reactions.add', [
                'channel' => $channel,
                'timestamp' => $messageTs,
                'name' => 'eyes',
            ]);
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
     * Handle a thread reply — answer the pending question if the task is
     * awaiting clarification, or create a follow-up when the task has an open PR.
     *
     * @param  array{channel?: string, thread_ts?: string, ts?: string, text?: string, subtype?: string, bot_id?: string, user?: string}  $event
     */
    private function handleThreadReply(array $event): JsonResponse
    {
        $channel = $event['channel'] ?? '';
        $threadTs = $event['thread_ts'] ?? '';

        if ($channel === '' || $threadTs === '') {
            return response()->json(['ok' => true]);
        }

        if ($this->wasHandledAsStoppedReply((string) $channel, (string) ($event['ts'] ?? ''))) {
            return response()->json(['ok' => true, 'skipped' => 'handled_as_stopped_reply']);
        }

        $clarificationTask = YakTask::where('slack_channel', $channel)
            ->where('slack_thread_ts', $threadTs)
            ->where('status', 'awaiting_clarification')
            ->first();

        if ($clarificationTask !== null) {
            $replyText = $event['text'] ?? '';
            TaskLogger::info($clarificationTask, 'Clarification received');

            if (RepoClarificationResolver::awaitingRepoChoice($clarificationTask)) {
                RepoClarificationResolver::resolve($clarificationTask, $replyText);
            } elseif (ClarificationMessage::acceptsReply($clarificationTask)) {
                app(ClarificationAnswerSubmitter::class)->submitReply(
                    $clarificationTask,
                    $replyText,
                    UserNameResolver::resolve((string) ($event['user'] ?? '')) ?? 'Slack user',
                    'slack',
                    $this->slackUser($event['user'] ?? null),
                );
            } else {
                SendNotificationJob::dispatch($clarificationTask, NotificationType::Clarification, ClarificationMessage::pointToForm($clarificationTask), personalize: false);
            }

            return response()->json(['ok' => true, 'handled' => 'clarification_reply']);
        }

        $heldTask = YakTask::where('slack_channel', $channel)
            ->where('slack_thread_ts', $threadTs)
            ->where('status', TaskStatus::AwaitingCoOwner)
            ->latest('id')
            ->first();

        if ($heldTask !== null) {
            if (trim((string) ($event['text'] ?? '')) === '') {
                return response()->json(['ok' => true]);
            }

            ['text' => $text, 'card' => $card] = $this->slackReply($event);

            TaskLogger::info($heldTask, 'Follow-up received via Slack thread while held for a co-owner');
            app(FollowUpTaskFactory::class)->create($heldTask, $text, 'slack', authorName: UserNameResolver::resolve((string) ($event['user'] ?? '')), slackFollowUpUserId: $event['user'] ?? null, replier: $this->slackUser($event['user'] ?? null), channelCard: $card);

            return response()->json(['ok' => true, 'handled' => 'follow_up']);
        }

        $followUpTask = YakTask::where('slack_channel', $channel)
            ->where('slack_thread_ts', $threadTs)
            ->whereNotNull('pr_url')
            ->latest()
            ->first();

        if ($followUpTask !== null) {
            if (trim((string) ($event['text'] ?? '')) === '') {
                return response()->json(['ok' => true]);
            }

            ['text' => $text, 'card' => $card] = $this->slackReply($event);

            if (! $followUpTask->prIsOpen()) {
                SendNotificationJob::dispatch($followUpTask, NotificationType::Error, "This PR is already merged or closed — start a new request and I'll pick it up.");

                Telemetry::feature('follow_up_declined', ['reason' => 'pr_closed'], task: $followUpTask, source: 'slack');

                return response()->json(['ok' => true, 'skipped' => 'pr_closed']);
            }

            TaskLogger::info($followUpTask, 'Follow-up received via Slack thread');
            app(FollowUpTaskFactory::class)->create($followUpTask, $text, 'slack', authorName: UserNameResolver::resolve((string) ($event['user'] ?? '')), slackFollowUpUserId: $event['user'] ?? null, replier: $this->slackUser($event['user'] ?? null), channelCard: $card);

            return response()->json(['ok' => true, 'handled' => 'follow_up']);
        }

        $researchTask = YakTask::where('slack_channel', $channel)
            ->where('slack_thread_ts', $threadTs)
            ->latest('id')
            ->first();

        if ($researchTask !== null && $researchTask->mode === TaskMode::Research && $researchTask->acceptsFollowUp()) {
            if (trim((string) ($event['text'] ?? '')) === '') {
                return response()->json(['ok' => true]);
            }

            ['text' => $text, 'card' => $card] = $this->slackReply($event);

            TaskLogger::info($researchTask, 'Research follow-up received via Slack thread');
            app(FollowUpTaskFactory::class)->create($researchTask, $text, 'slack', authorName: UserNameResolver::resolve((string) ($event['user'] ?? '')), slackFollowUpUserId: $event['user'] ?? null, replier: $this->slackUser($event['user'] ?? null), channelCard: $card);

            return response()->json(['ok' => true, 'handled' => 'follow_up']);
        }

        $activeTask = YakTask::where('slack_channel', $channel)
            ->where('slack_thread_ts', $threadTs)
            ->whereIn('status', [TaskStatus::Running, TaskStatus::AwaitingCi, TaskStatus::Retrying])
            ->latest()
            ->first();

        if ($activeTask !== null) {
            if (trim((string) ($event['text'] ?? '')) === '') {
                return response()->json(['ok' => true]);
            }

            ['text' => $text, 'card' => $card] = $this->slackReply($event);

            PendingSteeringMessage::queueFor($activeTask, $text, 'slack', authorName: UserNameResolver::resolve((string) ($event['user'] ?? '')), authorUserId: $this->slackUser($event['user'] ?? null)?->id, channelCard: $card);
            TaskLogger::info($activeTask, 'Steering reply queued (mid-run)');
            $this->reactToReply($channel, (string) ($event['ts'] ?? ''));

            return response()->json(['ok' => true, 'handled' => 'steering']);
        }

        $stoppedTask = $this->stoppedTaskInThread((string) $channel, (string) $threadTs);

        if ($stoppedTask !== null) {
            if (trim((string) ($event['text'] ?? '')) === '') {
                return response()->json(['ok' => true]);
            }

            ['text' => $text, 'card' => $card] = $this->slackReply($event);

            return $this->replyToStoppedTask($stoppedTask, $text, (string) $channel, (string) ($event['ts'] ?? ''), $event['user'] ?? null, $card);
        }

        return response()->json(['ok' => true]);
    }

    /**
     * A thread reply's text as Markdown, and the card the thread shows around it.
     *
     * @param  array<string, mixed>  $event
     * @return array{text: string, card: array<string, mixed>}
     */
    private function slackReply(array $event): array
    {
        $markup = SlackMarkup::toMarkdown((string) ($event['text'] ?? ''));
        $threadTs = $event['thread_ts'] ?? null;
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
     * The thread's newest task when it stopped without a PR, so a reply can retry it.
     */
    private function stoppedTaskInThread(string $channel, string $threadTs): ?YakTask
    {
        if ($channel === '' || $threadTs === '') {
            return null;
        }

        $task = YakTask::where('slack_channel', $channel)
            ->where('slack_thread_ts', $threadTs)
            ->latest('id')
            ->first();

        return $task !== null
            && $task->pr_url === null
            && in_array($task->status, [TaskStatus::Failed, TaskStatus::Expired, TaskStatus::Cancelled], true)
            ? $task
            : null;
    }

    /**
     * A reply that mentions Yak arrives twice, as an app mention and as a message.
     * Whichever arrives first claims the message, so the other leaves it alone.
     */
    private function wasHandledAsStoppedReply(string $channel, string $messageTs): bool
    {
        return $messageTs !== '' && Cache::has("slack-stopped-reply:{$channel}:{$messageTs}");
    }

    /**
     * @param  array<string, mixed>|null  $channelCard
     */
    private function replyToStoppedTask(YakTask $task, string $text, string $channel, string $messageTs, ?string $userId, ?array $channelCard = null): JsonResponse
    {
        if ($messageTs !== '' && ! Cache::add("slack-stopped-reply:{$channel}:{$messageTs}", true, 300)) {
            return response()->json(['ok' => true, 'skipped' => 'handled_as_stopped_reply']);
        }

        $reply = app(StoppedTaskReplies::class)->handle($task, $text, 'slack', UserNameResolver::resolve((string) $userId), authorUserId: $this->slackUser($userId)?->id, channelCard: $channelCard);
        SendNotificationJob::dispatch($task, NotificationType::Progress, $reply, personalize: false);

        return response()->json(['ok' => true, 'handled' => 'stopped_task_reply']);
    }
}
