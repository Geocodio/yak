<?php

namespace App\Services\Threads\PullRequests;

use App\Channels\GitHub\AppService;
use App\Jobs\RecordThreadStatesJob;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Writes the pull request facts the review queue reads (draft flag, head
 * commit, opened time, and each reviewer's latest verdict) onto the thread
 * repository rows a GitHub webhook belongs to.
 */
class PullRequestFacts
{
    public function __construct(private AppService $appService) {}

    /**
     * @return Collection<int, ThreadRepository>
     */
    public function rowsFor(string $repoFullName, int $prNumber): Collection
    {
        $slug = Repository::resolveFromGitHub(null, $repoFullName)?->slug;

        if ($slug === null) {
            return new Collection;
        }

        return ThreadRepository::query()->where('repo', $slug)->where('pull_request_number', $prNumber)->get();
    }

    /**
     * The rows a webhook concerns: those of the named pull requests, or, for an event that names none, those whose
     * head commit is the event's commit.
     *
     * @param  list<int>  $prNumbers
     * @return Collection<int, ThreadRepository>
     */
    public function rowsForEvent(string $repoFullName, array $prNumbers, ?string $headSha = null): Collection
    {
        $slug = Repository::resolveFromGitHub(null, $repoFullName)?->slug;

        if ($slug === null) {
            return new Collection;
        }

        $query = ThreadRepository::query()->where('repo', $slug);

        if ($prNumbers !== []) {
            return $query->whereIn('pull_request_number', $prNumbers)->get();
        }

        return $headSha === null || $headSha === '' ? new Collection : $query->where('pull_request_head_sha', $headSha)->get();
    }

    /**
     * Stamps the threads that own the rows, so a thread's state can tell when its pull request last moved.
     *
     * @param  Collection<int, ThreadRepository>  $rows
     */
    public function touchThreads(Collection $rows): void
    {
        $threadIds = $rows->pluck('thread_id')->unique()->values()->all();

        if ($threadIds !== []) {
            Thread::query()->withoutGlobalScopes()->whereIn('id', $threadIds)->update(['last_pull_request_event_at' => now()]);

            // A bulk update fires no model event, so the states of these threads are recorded here.
            foreach ($threadIds as $threadId) {
                RecordThreadStatesJob::dispatchFor($threadId);
            }
        }
    }

    /**
     * Replaces the requested reviewers with the payload's list of people (teams and bots are ignored).
     *
     * @param  array<string, mixed>  $pullRequest
     */
    public function recordRequestedReviewers(array $pullRequest, string $repoFullName): void
    {
        if (! is_array($pullRequest['requested_reviewers'] ?? null)) {
            return;
        }

        $logins = $this->reviewerLogins($pullRequest['requested_reviewers']);

        foreach ($this->rowsFor($repoFullName, (int) ($pullRequest['number'] ?? 0)) as $row) {
            $this->fillRequestedReviewers($row, $logins);
            $row->save();
        }
    }

    /**
     * Adds or removes one person from the requested reviewers.
     */
    public function recordReviewRequest(string $repoFullName, int $prNumber, string $login, bool $isRequested): void
    {
        $login = strtolower($login);

        if ($login === '' || strcasecmp($login, $this->appService->appBotLogin()) === 0) {
            return;
        }

        foreach ($this->rowsFor($repoFullName, $prNumber) as $row) {
            $logins = array_values(array_diff($row->pull_request_requested_reviewers ?? [], [$login]));
            $this->fillRequestedReviewers($row, $isRequested ? [...$logins, $login] : $logins);
            $row->save();
        }
    }

    /**
     * @param  list<string>  $logins
     */
    private function fillRequestedReviewers(ThreadRepository $row, array $logins): void
    {
        if (array_diff($logins, $row->pull_request_requested_reviewers ?? []) !== []) {
            $row->pull_request_review_requested_at = CarbonImmutable::now();
        }

        $row->pull_request_requested_reviewers = $logins;
    }

    /**
     * Stores whether GitHub asks for an approval before the merge. Leaves the stored answer unchanged when GitHub cannot say.
     */
    public function refreshReviewDecision(string $repoFullName, int $prNumber): void
    {
        $answer = rescue(fn (): ?array => $this->appService->reviewDecision((int) config('yak.channels.github.installation_id'), $repoFullName, $prNumber), null, false);

        if ($answer === null) {
            return;
        }

        foreach ($this->rowsFor($repoFullName, $prNumber) as $row) {
            $row->pull_request_review_decision = $answer['decision'];
            $row->pull_request_required_approvals = $answer['requiredApprovals'];
            $row->save();
        }
    }

    /**
     * @param  array<int, mixed>  $users
     * @return list<string>
     */
    private function reviewerLogins(array $users): array
    {
        $logins = [];

        foreach ($users as $user) {
            $login = strtolower((string) data_get($user, 'login', ''));

            // A bot can review under another login than the one that was asked, so its request would never clear.
            if ($login !== '' && data_get($user, 'type') !== 'Bot' && strcasecmp($login, $this->appService->appBotLogin()) !== 0) {
                $logins[] = $login;
            }
        }

        return array_values(array_unique($logins));
    }

    /**
     * @param  array<string, mixed>  $pullRequest
     */
    public function recordPullRequest(array $pullRequest, string $repoFullName): void
    {
        $number = (int) ($pullRequest['number'] ?? 0);

        foreach ($this->rowsFor($repoFullName, $number) as $row) {
            $row->pull_request_is_draft = (bool) ($pullRequest['draft'] ?? false);
            $row->review_bypass = $row->pull_request_is_draft ? $row->review_bypass : null;
            $row->pull_request_head_sha = $pullRequest['head']['sha'] ?? $row->pull_request_head_sha;
            $row->pull_request_base_branch = $pullRequest['base']['ref'] ?? $row->pull_request_base_branch;

            // A person, or GitHub with a merge of the default branch, can push to the branch too.
            if ($row->getOriginal('pull_request_head_sha') !== null && $row->isDirty('pull_request_head_sha')) {
                $row->last_pushed_sha = $row->pull_request_head_sha;
            }

            if ($row->pull_request_opened_at === null && isset($pullRequest['created_at'])) {
                $row->pull_request_opened_at = $pullRequest['created_at'];
            }

            foreach (['additions', 'deletions', 'changed_files'] as $column) {
                if (is_int($pullRequest[$column] ?? null)) {
                    $row->{$column} = $pullRequest[$column];
                }
            }

            $row->save();
        }
    }

    /**
     * @param  array<string, mixed>  $review
     */
    public function recordReview(array $review, string $action, string $repoFullName, int $prNumber): void
    {
        $login = strtolower((string) ($review['user']['login'] ?? ''));

        if ($login === '' || strcasecmp($login, $this->appService->appBotLogin()) === 0) {
            return;
        }

        $incoming = $action === 'dismissed' ? 'dismissed' : strtolower((string) ($review['state'] ?? ''));

        foreach ($this->rowsFor($repoFullName, $prNumber) as $row) {
            $reviews = $row->pull_request_reviews ?? [];
            $existing = $reviews[$login] ?? null;
            $state = self::mergeReview($existing, $incoming);
            $reviews[$login] = [
                'state' => $state,
                'commitSha' => $existing !== null && $state === $existing['state'] && $incoming !== $state
                    ? $existing['commitSha']
                    : ($review['commit_id'] ?? null),
            ];
            $row->pull_request_reviews = $reviews;

            if ($incoming !== 'dismissed') {
                $row->pull_request_requested_reviewers = array_values(array_diff($row->pull_request_requested_reviewers ?? [], [$login]));
            }

            $row->save();
        }
    }

    /**
     * A comment never replaces an approval or a change request.
     *
     * @param  array{state: string, commitSha: string|null}|null  $existing
     */
    public static function mergeReview(?array $existing, string $state): string
    {
        if ($state === 'commented' && in_array($existing['state'] ?? null, ['approved', 'changes_requested'], true)) {
            return $existing['state'];
        }

        return $state;
    }
}
