<?php

namespace App\Jobs;

use App\Channels\ChannelRegistry;
use App\Channels\Contracts\NotificationDriver;
use App\Channels\Slack\NotificationDriver as SlackNotificationDriver;
use App\Channels\Slack\SlackText;
use App\DataTransferObjects\TaskStop;
use App\Enums\NotificationType;
use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Facades\Telemetry;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Services\CiFailure\CiFailureNotificationGate;
use App\Services\CiFailure\CiFailureOutcome;
use App\Services\CiFailure\CiFailureTaskCreator;
use App\Services\DirectMessageRecipients;
use App\Services\Linear\LinearIssueSync;
use App\Services\Linear\ThreadLinearIssues;
use App\Services\Tasks\StopMessage;
use App\Services\Threads\PublicRepos\PublicRepoSentence;
use App\Services\Threads\ThreadNotificationGuard;
use App\Services\YakPersonality;
use App\Support\TaskContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * The single place Yak sends task notifications from. The message goes to
 * the channel the task came from first, then as a Slack direct message to
 * whoever DirectMessageRecipients names.
 */
class SendNotificationJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 30;

    /** @var array<int, int> */
    public array $backoff = [1, 5, 10];

    private const int HEADLINE_TITLE_LENGTH = 80;

    /**
     * An ordinary property with a default, so a job queued before it existed still has a value when it is read.
     */
    public ?string $publicRepoSentence = null;

    /**
     * @param  bool  $personalize  False when the message is already in the Yak voice, for example a research answer with a report link appended after the rewrite.
     * @param  User|null  $actingUser  Who caused the event; a Cancelled notice names them.
     * @param  bool  $directMessagesOnly  True when the source channel was already told directly, as Linear's webhook does within its ten-second limit.
     * @param  TaskStop|null  $stop  Why the task stopped; when set, each destination gets its own verbatim stop message.
     * @param  string|null  $publicRepoSentence  Fixed text that goes after the message as its own paragraph, never rewritten by the personality.
     */
    public function __construct(
        public readonly YakTask $task,
        public readonly NotificationType $type,
        public readonly string $message,
        public readonly bool $personalize = true,
        public readonly ?User $actingUser = null,
        public readonly bool $directMessagesOnly = false,
        public readonly ?TaskStop $stop = null,
        ?string $publicRepoSentence = null,
    ) {
        $this->publicRepoSentence = $publicRepoSentence;
        $this->onQueue('default');
    }

    public function failed(?\Throwable $e): void
    {
        Log::channel('yak')->error(self::class . ' failed', [
            'task_id' => $this->task->id,
            'error' => $e?->getMessage() ?? 'Job failed without exception',
            'exception_class' => $e !== null ? get_class($e) : null,
        ]);
    }

    public function handle(ChannelRegistry $registry): void
    {
        TaskContext::set($this->task);

        try {
            if ($this->isCancelledByStarter()) {
                return;
            }

            if ($this->isRepeatedCiFailure()) {
                return;
            }

            $thread = $this->privateThread();
            $driver = $this->directMessagesOnly || $thread !== null ? null : $this->resolveDriver($registry);
            $recipients = app(DirectMessageRecipients::class)->for($this->task, $this->type);

            if ($thread !== null) {
                $recipients = array_values(array_filter(
                    $recipients,
                    fn (User $user): bool => app(ThreadNotificationGuard::class)->mayNotify($user, $thread),
                ));
            }

            $linearIssues = $this->directMessagesOnly ? [] : app(ThreadLinearIssues::class)->forTask($this->task);

            if ($driver === null && $recipients === [] && count($linearIssues) === 0) {
                return;
            }

            $personalizedMessage = $this->personalize && $this->stop === null
                ? $this->keepNumberedOptions(YakPersonality::generate($this->type, $this->message))
                : $this->message;
            $sourceMessage = $this->stop !== null ? StopMessage::forSourceChannel($this->task, $this->stop) : PublicRepoSentence::appendTo($personalizedMessage, $this->sentenceFor((string) $this->task->source === 'slack'));
            $directMessage = $this->stop !== null ? StopMessage::forDirectMessage($this->task, $this->stop) : PublicRepoSentence::appendTo($personalizedMessage, $this->sentenceFor(true));

            // Linear keeps its own failures to itself, so a try after the one that told it is for the source channel only.
            $toldLinear = 'notification-told-linear:' . $this->job?->uuid();

            if (count($linearIssues) > 0 && ($this->job === null || ! Cache::has($toldLinear))) {
                $linearMessage = $this->stop !== null ? StopMessage::forSourceChannel($this->task, $this->stop) : PublicRepoSentence::appendTo($personalizedMessage, $this->sentenceFor(false));

                Telemetry::time('notification.sent', fn () => app(LinearIssueSync::class)->notify($this->task, $this->type, $linearMessage), [
                    'type' => $this->type->value,
                    'channel' => 'linear',
                    'length' => mb_strlen($linearMessage),
                ], task: $this->task);

                Cache::put($toldLinear, true, now()->addDay());
            }

            if ($driver !== null) {
                Telemetry::time('notification.sent', fn () => $driver->send($this->task, $this->type, $sourceMessage), [
                    'type' => $this->type->value,
                    'channel' => strtolower(explode('\\', $driver::class)[2] ?? 'unknown'),
                    'length' => mb_strlen($sourceMessage),
                ], task: $this->task);
            }

            foreach ($recipients as $recipient) {
                $this->sendDirectMessage($recipient, $directMessage);
            }
        } finally {
            TaskContext::clear();
        }
    }

    /**
     * The fixed sentence for a destination; Slack reads `&`, `<` and `>` as markup, so it is escaped there.
     */
    private function sentenceFor(bool $isSlack): ?string
    {
        return $this->publicRepoSentence !== null && $isSlack ? SlackText::escape($this->publicRepoSentence) : $this->publicRepoSentence;
    }

    /**
     * A ci-failure task that failed, or finished without a fix, tells a person
     * only on the claim's first failure or when the outcome changes.
     */
    private function isRepeatedCiFailure(): bool
    {
        if ($this->task->source !== CiFailureTaskCreator::SOURCE) {
            return false;
        }

        $isUnfixed = $this->type === NotificationType::Error
            || ($this->type === NotificationType::Result
                && ($this->task->pr_url === null || ! in_array(CiFailureOutcome::fromSummary($this->task->result_summary), [CiFailureOutcome::Fixed, CiFailureOutcome::UnverifiedFix], true)));

        return $isUnfixed && ! CiFailureNotificationGate::shouldNotify($this->task);
    }

    /**
     * The task's thread when it is private, whose tasks never post to a
     * shared channel. A direct message goes only to people who can see it.
     */
    private function privateThread(): ?Thread
    {
        $thread = $this->task->thread;

        return $thread !== null && $thread->isPrivate() ? $thread : null;
    }

    /**
     * The person who started a task, or the owner they handed the thread to, gets no notice about their own cancel.
     */
    private function isCancelledByStarter(): bool
    {
        return $this->type === NotificationType::Cancelled
            && $this->actingUser !== null
            && $this->actingUser->is($this->task->standInFor($this->task->startedBy));
    }

    /**
     * A failed direct message is logged, not thrown, because a retry of the
     * job would post to the source channel a second time.
     */
    private function sendDirectMessage(User $recipient, string $personalizedMessage): void
    {
        try {
            Telemetry::time(
                'notification.sent',
                fn () => app(SlackNotificationDriver::class)->sendDirect($recipient, $this->task, $this->type, $personalizedMessage, $this->headline()),
                [
                    'type' => $this->type->value,
                    'channel' => 'slack_dm',
                    'length' => mb_strlen($personalizedMessage),
                ],
                task: $this->task,
            );
        } catch (\Throwable $e) {
            Log::channel('yak')->warning('Direct message failed', [
                'task_id' => $this->task->id,
                'user_id' => $recipient->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * The fixed first line of a direct message and its Slack fallback text,
     * so a lock screen shows what happened and to which task.
     */
    private function headline(): string
    {
        $title = Str::limit($this->task->headline(), self::HEADLINE_TITLE_LENGTH);
        if ($this->stop !== null) {
            return "{$this->stop->kind->headlinePrefix()}: {$title}";
        }

        $repository = (string) $this->task->repo;
        $isSetup = $this->task->mode === TaskMode::Setup;

        return match ($this->type) {
            NotificationType::Clarification => "Yak needs an answer: {$title}",
            NotificationType::HeldStep => "Step held: {$title}",
            NotificationType::Reminder => "Still waiting for your answer: {$title}",
            NotificationType::Result => match (true) {
                $isSetup => "Setup finished: {$repository}",
                $this->task->pr_url !== null && $this->task->parent_task_id !== null => "PR updated: {$title}",
                $this->task->pr_url !== null => "PR ready: {$title}",
                default => "Answer ready: {$title}",
            },
            NotificationType::Error => match (true) {
                $isSetup => "Setup failed: {$repository}",
                $this->task->status === TaskStatus::Success => "Video failed: {$title}",
                default => "Failed: {$title}",
            },
            NotificationType::Cancelled => 'Cancelled by ' . ($this->actingUser->name ?? 'someone else') . ": {$title}",
            default => $title,
        };
    }

    /**
     * Channels without buttons rely on the numbered option lines in a
     * clarification or reminder message. When the personality rewrite dropped or
     * reworded any of them, the original lines are appended so the user
     * can still reply with a number.
     */
    private function keepNumberedOptions(string $personalizedMessage): string
    {
        if (! in_array($this->type, [NotificationType::Clarification, NotificationType::Reminder], true)) {
            return $personalizedMessage;
        }

        if (preg_match_all('/^\d+\. .+$/m', $this->message, $matches) < 1) {
            return $personalizedMessage;
        }

        $missing = array_filter(
            $matches[0],
            fn (string $line): bool => ! str_contains($personalizedMessage, $line),
        );

        if ($missing === []) {
            return $personalizedMessage;
        }

        return rtrim($personalizedMessage) . "\n\n" . implode("\n", $matches[0]);
    }

    /**
     * The driver of the channel the task came from. A task posts to GitHub
     * only when it came from GitHub; other sources never fall back to a pull
     * request comment.
     */
    private function resolveDriver(ChannelRegistry $registry): ?NotificationDriver
    {
        $sourceChannel = $registry->for((string) $this->task->source);

        // Linear's tickets are told through the family's linked tickets, whatever channel the task came from.
        if ($sourceChannel === null || $sourceChannel->name() === 'linear' || ! $sourceChannel->enabled()) {
            return null;
        }

        return $sourceChannel->notificationDriver();
    }
}
