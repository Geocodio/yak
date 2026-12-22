<?php

namespace App\Services\Tasks;

use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Exceptions\ThreadActionRefused;
use App\Models\PendingSteeringMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\RepoClarificationResolver;
use App\Services\RepoDetector;
use Closure;
use Throwable;

/**
 * Answers a reply on a task that has stopped without a PR: a reply to a
 * failed or expired task retries it with the reply as a note.
 */
class StoppedTaskReplies
{
    private const CANNOT_RETRY = "Yak can't retry this one. Start a new request and it'll pick it up.";

    private const TRY_AGAIN_LATER = "Yak couldn't restart this right now. Reply again in a moment.";

    public function __construct(private readonly TaskActions $taskActions) {}

    /**
     * Whether a reply to this task retries it with the reply as a note: it failed or expired without a
     * pull request and is not a review or a setup run.
     */
    public static function appliesTo(YakTask $task): bool
    {
        return in_array($task->status, [TaskStatus::Failed, TaskStatus::Expired], true)
            && $task->pr_url === null
            && ! in_array($task->mode, [TaskMode::Review, TaskMode::Setup], true)
            && ! $task->acceptsFollowUp();
    }

    /**
     * @param  Closure(PendingSteeringMessage): mixed|null  $afterNoteQueued  runs once the reply is queued as a note, so a caller can attach files to it
     * @param  int|null  $authorUserId  the Yak user who wrote the reply, stored on the note
     * @param  array<string, mixed>|null  $channelCard  where the reply came from, which the thread shows as a card
     * @param  array<string, mixed>|null  $answeredQuestions  the questions the reply answers, which the thread shows as a card
     * @return string the reply to post back to the starter
     */
    public function handle(YakTask $task, string $message, string $source, ?string $authorName = null, ?Closure $afterNoteQueued = null, ?int $authorUserId = null, ?array $channelCard = null, ?array $answeredQuestions = null): string
    {
        if ($task->status === TaskStatus::Cancelled) {
            return $source === 'slack'
                ? 'This was stopped. Start a new request to try again.'
                : 'This was stopped. Delegate it to Yak again to start over.';
        }

        $author = $authorUserId === null ? null : User::query()->find($authorUserId);

        if (! RepoDetector::activeFor(null)->where('slug', $task->repo)->exists()) {
            return $this->chooseRepository($task, $message, RepoDetector::activeSlugsFor($author), $author);
        }

        $isAlreadyActive = in_array($task->status, [TaskStatus::Pending, TaskStatus::Running, TaskStatus::Retrying, TaskStatus::AwaitingCi], true);

        $note = PendingSteeringMessage::queueFor($task, $message, $source, authorName: $authorName, authorUserId: $authorUserId, channelCard: $channelCard, answeredQuestions: $answeredQuestions);

        if ($afterNoteQueued !== null) {
            $afterNoteQueued($note);
        }

        try {
            $this->taskActions->retry($task, note: $note);
        } catch (ThreadActionRefused) {
            $note->withdraw();

            return self::CANNOT_RETRY;
        } catch (Throwable $exception) {
            $note->withdraw();
            report($exception);

            return self::TRY_AGAIN_LATER;
        }

        return $isAlreadyActive ? 'Yak is already on it. Your note is included.' : 'Trying again with your note.';
    }

    /**
     * @param  list<string>  $openSlugs  the active repositories that the author can open
     */
    private function chooseRepository(YakTask $task, string $message, array $openSlugs, ?User $author): string
    {
        $slug = RepoClarificationResolver::matchSlug($openSlugs, $message);

        if ($slug === null) {
            return 'Which repository? One of: ' . implode(', ', $openSlugs) . '.';
        }

        try {
            $this->taskActions->reroute($task, $slug, $author);
        } catch (ThreadActionRefused) {
            return self::CANNOT_RETRY;
        } catch (Throwable $exception) {
            report($exception);

            return self::TRY_AGAIN_LATER;
        }

        return "Working in {$slug} now.";
    }
}
