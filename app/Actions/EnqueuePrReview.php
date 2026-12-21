<?php

namespace App\Actions;

use App\Channels\GitHub\AllowedPeople;
use App\Channels\GitHub\YakPullRequests;
use App\Enums\ReviewSkipCode;
use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Models\PrReviewSkip;
use App\Models\Repository;
use App\Models\YakTask;
use App\Services\DeepReview\StaleDeepReviews;
use App\Services\ReviewCoverage;
use App\Services\TaskJobResolver;

class EnqueuePrReview
{
    /**
     * @param  array<string, mixed>  $prPayload
     * @param  ?ReviewSkipCode  $bypass  the one skip reason this review ignores, when a person asked for it once
     */
    public function __invoke(Repository $repository, array $prPayload, string $reviewScope, ?string $incrementalBaseSha = null, ?ReviewSkipCode $bypass = null): ?YakTask
    {
        // Fails closed: a bypassed reason never hides another one.
        if (array_diff(array_map(fn (ReviewSkipCode $code): string => $code->value, $this->originSkipCodes($repository, $prPayload)), [$bypass?->value]) !== []) {
            return null;
        }

        $prUrl = (string) $prPayload['html_url'];
        $headSha = (string) $prPayload['head']['sha'];

        if ($this->isDuplicate($prUrl, $headSha)) {
            return null;
        }

        $title = (string) ($prPayload['title'] ?? '');
        $description = "Review PR #{$prPayload['number']}" . ($title !== '' ? ": {$title}" : '');

        PrReviewSkip::query()->where('pr_url', $prUrl)->delete();

        app(StaleDeepReviews::class)->cancelOlderThan($prUrl, $headSha);

        return YakTask::create([
            'mode' => TaskMode::Review,
            'source' => 'github',
            'description' => $description,
            'repo' => $repository->slug,
            'external_id' => $prUrl,
            'pr_url' => $prUrl,
            'branch_name' => (string) $prPayload['head']['ref'],
            'context' => json_encode([
                'pr_number' => (int) $prPayload['number'],
                'head_sha' => $headSha,
                'head_ref' => (string) $prPayload['head']['ref'],
                'base_sha' => (string) $prPayload['base']['sha'],
                'base_ref' => (string) $prPayload['base']['ref'],
                'author' => (string) $prPayload['user']['login'],
                'title' => (string) ($prPayload['title'] ?? ''),
                'body' => (string) ($prPayload['body'] ?? ''),
                'review_scope' => $reviewScope,
                'incremental_base_sha' => $incrementalBaseSha,
                'skip_bypass' => $bypass?->value,
            ]),
            'status' => 'pending',
        ]);
    }

    /**
     * Why a pull request must not be reviewed, or null when it may be.
     *
     * @param  array<string, mixed>  $pr
     */
    public function skipReason(Repository $repository, array $pr): ?string
    {
        return $this->skipCode($repository, $pr)?->message();
    }

    /**
     * @param  array<string, mixed>  $pr
     */
    public function skipCode(Repository $repository, array $pr): ?ReviewSkipCode
    {
        return $this->skipCodes($repository, $pr)[0] ?? null;
    }

    /**
     * The first reason that still holds when a person asked to ignore one.
     *
     * @param  array<string, mixed>  $pr
     */
    public function skipCodeUnless(Repository $repository, array $pr, ?ReviewSkipCode $bypass): ?ReviewSkipCode
    {
        return array_values(array_filter($this->skipCodes($repository, $pr), fn (ReviewSkipCode $code): bool => $code !== $bypass))[0] ?? null;
    }

    /**
     * Every reason a pull request must not be reviewed, in the order `skipCode()` gives the first of them. A review a
     * person asked for once may ignore one reason, never another one hidden behind it.
     *
     * @param  array<string, mixed>  $pr
     * @return list<ReviewSkipCode>
     */
    public function skipCodes(Repository $repository, array $pr): array
    {
        return [
            ...(! $repository->is_active ? [ReviewSkipCode::RepositoryInactive] : []),
            ...(! $repository->settings()->reviewEnabled() ? [ReviewSkipCode::ReviewDisabled] : []),
            ...((bool) ($pr['draft'] ?? false) ? [ReviewSkipCode::Draft] : []),
            ...(! config('yak.pr_review.self_review_enabled') && YakPullRequests::isYaks($repository->github_full_name, (int) ($pr['number'] ?? 0), (string) ($pr['user']['login'] ?? '')) ? [ReviewSkipCode::YakAuthoredSelfReviewOff] : []),
            ...$this->originSkipCodes($repository, $pr),
        ];
    }

    /**
     * A pull request is reviewed only when its head is a branch of the base
     * repository and its author is a person allowed to start Yak, or a bot when the repo is private.
     *
     * @param  array<string, mixed>  $pr
     */
    public function originSkipReason(Repository $repository, array $pr): ?string
    {
        return $this->originSkipCode($repository, $pr)?->message();
    }

    /**
     * @param  array<string, mixed>  $pr
     */
    public function originSkipCode(Repository $repository, array $pr): ?ReviewSkipCode
    {
        return $this->originSkipCodes($repository, $pr)[0] ?? null;
    }

    /**
     * Every reason the origin of a pull request keeps it from a review: a fork, a bot in a public repository, an author
     * who is not allowed. Empty when it may be reviewed.
     *
     * @param  array<string, mixed>  $pr
     * @return list<ReviewSkipCode>
     */
    public function originSkipCodes(Repository $repository, array $pr): array
    {
        $author = (array) ($pr['user'] ?? []);
        $login = (string) ($author['login'] ?? '');
        $isBot = ($author['type'] ?? null) === 'Bot' || str_ends_with($login, '[bot]');

        return [
            ...($repository->opensFromFork($pr) ? [ReviewSkipCode::Fork] : []),
            ...($isBot && $repository->isPublicOnGitHub() ? [ReviewSkipCode::BotInPublicRepository] : []),
            ...(! $isBot && ! app(AllowedPeople::class)->permits($repository->github_full_name, $author) ? [ReviewSkipCode::AuthorNotAllowed] : []),
        ];
    }

    /**
     * Records that a pull request was left unreviewed and why, so the thread that holds it can say so. A later
     * review of the same pull request clears the record.
     *
     * @param  array<string, mixed>  $pr
     */
    public function recordSkip(Repository $repository, array $pr, ReviewSkipCode $code): void
    {
        $prUrl = (string) ($pr['html_url'] ?? '');

        if ($prUrl === '') {
            return;
        }

        PrReviewSkip::query()->updateOrCreate(['pr_url' => $prUrl], [
            'repo' => $repository->slug,
            'pr_number' => (int) ($pr['number'] ?? 0),
            'head_sha' => isset($pr['head']['sha']) ? (string) $pr['head']['sha'] : null,
            'code' => $code->value,
            'reason' => $code->label(),
            'skipped_at' => now(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $prPayload
     */
    public function dispatch(Repository $repository, array $prPayload, string $reviewScope, ?string $incrementalBaseSha = null, ?ReviewSkipCode $bypass = null): ?YakTask
    {
        $task = $this($repository, $prPayload, $reviewScope, $incrementalBaseSha, $bypass);

        if ($task !== null && ! $this->isAwaitingSetup($repository)) {
            TaskJobResolver::dispatch($task);
        }

        return $task;
    }

    /**
     * Reviews the commits Yak has not read yet, or the whole PR when it has
     * read none. Null when the PR must not be reviewed or a
     * review of this head is already queued.
     *
     * @param  array<string, mixed>  $prPayload
     */
    public function dispatchReReview(Repository $repository, array $prPayload, ?ReviewSkipCode $bypass = null): ?YakTask
    {
        if ($this->skipCodeUnless($repository, $prPayload, $bypass) !== null) {
            return null;
        }

        [$scope, $incrementalBase] = $this->unreadRange($prPayload);

        return $this->dispatch($repository, $prPayload, $scope, $incrementalBase, $bypass);
    }

    /**
     * The range of the next review: from the last commit Yak has fully read. When that is the head itself, a person
     * asked for the same review again, so it reads the same range.
     *
     * @param  array<string, mixed>  $prPayload
     * @return array{0: 'full'|'incremental', 1: ?string} the scope and the commit an incremental review starts from
     */
    public function unreadRange(array $prPayload): array
    {
        $latest = app(ReviewCoverage::class)->latest((string) $prPayload['html_url'], (string) ($prPayload['base']['ref'] ?? ''));

        $base = $latest?->commit_sha_reviewed === (string) $prPayload['head']['sha'] ? $latest->incremental_base_sha : $latest?->commit_sha_reviewed;

        return $base === null ? ['full', null] : ['incremental', $base];
    }

    /**
     * Dispatches the reviews held back while the repository's setup ran.
     * A Pending review that is already queued gets a second copy, which the
     * atomic task claim discards.
     */
    public function releaseHeld(Repository $repository): void
    {
        YakTask::query()
            ->where('mode', TaskMode::Review)
            ->where('repo', $repository->slug)
            ->where('status', TaskStatus::Pending)
            ->each(fn (YakTask $task) => TaskJobResolver::dispatch($task));
    }

    /**
     * A review queued while setup is building the sandbox has nothing to run
     * against yet, so it waits for setup instead of being refused.
     */
    private function isAwaitingSetup(Repository $repository): bool
    {
        return empty($repository->sandbox_snapshot)
            && in_array($repository->setup_status, ['pending', 'running'], true);
    }

    private function isDuplicate(string $prUrl, string $headSha): bool
    {
        $candidates = YakTask::query()
            ->where('mode', TaskMode::Review)
            ->where('external_id', $prUrl)
            ->whereIn('status', ['pending', 'running'])
            ->get(['context']);

        foreach ($candidates as $task) {
            if (self::isAtHead($task, $headSha)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a review task was queued for this head commit.
     */
    public static function isAtHead(YakTask $task, string $headSha): bool
    {
        $context = json_decode((string) $task->context, true);

        return is_array($context) && ($context['head_sha'] ?? null) === $headSha;
    }
}
