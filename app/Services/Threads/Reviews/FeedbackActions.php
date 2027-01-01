<?php

namespace App\Services\Threads\Reviews;

use App\Exceptions\ThreadActionRefused;
use App\Jobs\Threads\PostReviewReplyJob;
use App\Models\ActionRun;
use App\Models\ReviewAddressItem;
use App\Models\Thread;
use App\Models\User;
use App\Services\Remote\ActionRuns;
use App\Services\Threads\ThreadPageRevision;
use App\Services\Threads\ThreadTurns;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * What a person does about something people said on a pull request, besides asking Yak for a fix: answer it under their
 * own name, or choose between two people who want different things. Writes rows and queues jobs; nothing here waits for
 * GitHub.
 *
 * @phpstan-import-type FeedbackSubject from TeammateFeedback
 */
class FeedbackActions
{
    public function __construct(
        private readonly TeammateFeedback $feedback,
        private readonly ReviewAddressItems $items,
        private readonly ThreadTurns $turns,
    ) {}

    /**
     * Sends a reply as the person: what they wrote, or Yak's answer as they left it. The text is stored first, so it stays
     * when GitHub refuses it. Pressing twice sends it once.
     *
     * @param  array{number: int, repo: string, url: string}  $pullRequest
     *
     * @throws ThreadActionRefused
     */
    public function reply(Thread $thread, User $person, array $pullRequest, string $key, string $body): void
    {
        $body = trim($body);
        $stopped = null;

        $item = DB::transaction(function () use ($thread, $person, $pullRequest, $key, $body, &$stopped): ?ReviewAddressItem {
            Thread::query()->whereKey($thread->id)->lockForUpdate()->first();
            $subject = $this->subject($pullRequest, $key);
            $last = ReviewAddressItem::query()->where('thread_id', $thread->id)->where('item_key', $key)->latest('id')->first();

            if ($subject['clash'] !== null) {
                throw self::refused('Two people want different things here. Choose one of them first.');
            }

            if ($last !== null && self::isSameOnItsWay($thread, $last, $person, $body)) {
                return null;
            }

            // The same words after a new comment are a new reply.
            if ($last?->reply_status === 'posted' && $subject['isSettled'] && $last->reply_decided_by_user_id === $person->id && trim((string) $last->reply_body) === $body) {
                return null;
            }

            $isInTurn = $last !== null && $last->task_run_id !== null && in_array($last->status, ReviewAddressItem::OPEN_STATUSES, true) && ThreadTurns::activeTurn($thread)?->id === $last->task_run_id;

            if ($isInTurn && $last->status !== 'queued') {
                throw self::refused('Yak works on this now. Reply when it is done.');
            }

            if ($isInTurn) {
                $last->update(['status' => 'skipped', 'taken_off_by_user_id' => $person->id, 'why' => "Answered by {$person->name}."]);
                $stopped = $last;
            }

            $isDraft = $last !== null && ! $isInTurn && in_array($last->reply_status, ['ready', 'failed', 'posting'], true);

            if ($isDraft) {
                $item = $last;
                // The person answers everything they saw, also what came after the draft.
                $item->forceFill(['created_at' => TeammateFeedback::lastSaidAt($subject) ?? now(), ...(in_array($item->status, TeammateFeedback::SETTLED, true) ? [] : ['status' => 'handled', 'why' => "Answered by {$person->name}."])]);
            } else {
                // A reply under a fix leaves it fixed.
                $isFixed = $subject['isSettled'] && $last?->status === 'fixed';
                $this->dropPress($thread, $key);
                $item = $this->row($thread, $pullRequest, $subject, [
                    'status' => $isFixed ? 'fixed' : 'handled',
                    'sha' => $isFixed ? $last->sha : null,
                    'why' => $isFixed ? $last->why : "Answered by {$person->name}.",
                ]);
            }

            $item->update(['reply_body' => $body, 'reply_status' => 'posting', 'reply_error' => null, 'reply_decided_by_user_id' => $person->id]);
            // Under the same lock, so nobody finds a reply on its way without a run and takes it again.
            ActionRuns::startAndDispatch($thread, PostReviewReplyJob::kind($item->id), $person, fn (ActionRun $run) => PostReviewReplyJob::dispatch($run->id, $item->id, $person->id)->afterCommit());

            return $item;
        });

        if ($item === null) {
            return;
        }

        if ($stopped !== null) {
            $this->turns->steer($thread, "{$person->name} answers {$key} themselves. Leave it as it is.", null, null);
        }

        ThreadPageRevision::bump($thread->id);
    }

    /**
     * Whether this very reply is on its way already, so a second press does nothing. Another text, or somebody else's
     * reply, is refused, so nobody believes that theirs went out.
     *
     * @throws ThreadActionRefused
     */
    public static function isSameOnItsWay(Thread $thread, ReviewAddressItem $item, User $person, ?string $body): bool
    {
        $run = $item->reply_status === 'posting' ? ActionRuns::latest($thread, PostReviewReplyJob::kind($item->id)) : null;

        if ($run?->status !== 'pending' || $run->isStale()) {
            return false;
        }

        if ($item->reply_decided_by_user_id !== $person->id) {
            throw self::refused('Somebody else is sending a reply here. Yours did not go out.');
        }

        return $body === null || trim((string) $item->reply_body) === trim($body) ? true : throw self::refused('Your last reply here is still on its way. Send this one when it is there.');
    }

    /**
     * Ends a disagreement: Yak does what one person asked, and the others get a reply with the reason. That reply waits, so
     * the person reads it before it goes out.
     *
     * @param  array{number: int, repo: string, url: string}  $pullRequest
     * @param  string|null  $login  the person whose way it is; null for nobody
     *
     * @throws ThreadActionRefused
     */
    public function choose(Thread $thread, User $person, array $pullRequest, string $clash, ?string $login, string $reason): void
    {
        DB::transaction(function () use ($thread, $person, $pullRequest, $clash, $login, $reason): void {
            Thread::query()->whereKey($thread->id)->lockForUpdate()->first();
            $members = collect($this->feedback->subjects($pullRequest['url'], $pullRequest['repo']))->where('clash', $clash);
            $isTheirs = fn (array $subject): bool => $login !== null && strcasecmp($subject['author'], $login) === 0;

            if ($members->isEmpty() || ($login !== null && ! $members->contains($isTheirs))) {
                throw self::refused('Somebody chose already, or the comments changed.');
            }

            $members->each(fn (array $subject) => $subject['row']->update(['clash' => null]));

            foreach ($members as $subject) {
                if ($isTheirs($subject)) {
                    if (! ($subject['isSettled'] && $subject['last']?->status === 'fixed')) {
                        $this->items->request($thread, $person, $pullRequest['url'], $subject['key'], 'fix');
                    }

                    continue;
                }

                $this->dropPress($thread, $subject['key']);
                $this->row($thread, $pullRequest, $subject, [
                    'status' => 'wont_fix',
                    'why' => Str::limit(trim($reason) === '' ? "{$person->name} chose another way." : trim($reason), 290),
                    'requested_by_user_id' => $person->id,
                    'reply_body' => self::reasonFor($login, $reason),
                    'reply_status' => 'ready',
                    'reply_decided_by_user_id' => $person->id,
                ]);
            }
        });

        ThreadPageRevision::bump($thread->id);
    }

    private static function reasonFor(?string $login, string $reason): string
    {
        $start = $login === null ? 'Thanks. We keep it as it is' : "Thanks. We go with what @{$login} asked for here";

        return trim($reason) === '' ? "{$start}." : "{$start}: " . trim($reason);
    }

    /**
     * A press that no fix turn has taken up yet ends when the person decides something else.
     */
    private function dropPress(Thread $thread, string $key): void
    {
        ReviewAddressItem::query()->where('thread_id', $thread->id)->where('item_key', $key)->whereNull('task_run_id')->whereNotNull('request')->where('status', 'queued')->delete();
    }

    /**
     * @param  array{number: int, repo: string, url: string}  $pullRequest
     * @return FeedbackSubject
     *
     * @throws ThreadActionRefused
     */
    private function subject(array $pullRequest, string $key): array
    {
        return $this->feedback->find($pullRequest['url'], $pullRequest['repo'], $key) ?? throw self::refused('This comment is gone from GitHub.');
    }

    /**
     * @param  array{number: int, repo: string, url: string}  $pullRequest
     * @param  FeedbackSubject  $subject
     * @param  array<string, mixed>  $attributes
     */
    private function row(Thread $thread, array $pullRequest, array $subject, array $attributes): ReviewAddressItem
    {
        return ReviewAddressItem::query()->create([
            'thread_id' => $thread->id,
            'task_run_id' => null,
            'repo' => $pullRequest['repo'],
            'pr_number' => $pullRequest['number'],
            'pr_url' => $pullRequest['url'],
            'item_key' => $subject['key'],
            'kind' => $subject['kind'],
            'source' => 'teammate',
            'author_login' => $subject['author'],
            'file_path' => $subject['file'],
            'line_number' => $subject['line'],
            'summary' => Str::limit(TeammateFeedback::summary($subject), 290),
            'created_at' => TeammateFeedback::lastSaidAt($subject) ?? now(),
            ...$attributes,
        ]);
    }

    private static function refused(string $sentence): ThreadActionRefused
    {
        return new ThreadActionRefused(ThreadActionRefused::REVIEW_ADDRESS, $sentence, [], 422);
    }
}
