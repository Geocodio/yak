<?php

namespace App\Jobs\Reviews;

use App\Exceptions\ThreadActionRefused;
use App\Jobs\Threads\ThreadActionJob;
use App\Models\ActionRun;
use App\Models\Repository;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Services\Remote\RemoteAudience;
use App\Services\Reviews\PullRequestSync;
use App\Services\Reviews\ReviewReads;
use App\Services\Threads\PullRequests\PullRequestMerger;

/**
 * Merges a pull request from its review page, as the person who clicked, only the commit they saw and never past a rule.
 */
class MergeReviewedPullRequestJob extends ThreadActionJob
{
    public int $timeout = 140;

    public function __construct(int $actionRunId, public readonly int $userId, public readonly int $repositoryId, public readonly int $number, public readonly string $headSha)
    {
        parent::__construct($actionRunId);
    }

    public static function kindFor(int $repositoryId, int $number): string
    {
        return "review.merge:{$repositoryId}:{$number}";
    }

    protected function failureMessage(): string
    {
        return 'Yak could not merge the pull request.';
    }

    protected function perform(ActionRun $run): void
    {
        $run->heartbeat();
        $user = User::query()->findOrFail($this->userId);
        $repository = Repository::query()->withoutGlobalScopes()->findOrFail($this->repositoryId);
        // The merger also takes a row that is not stored, for a pull request that no thread holds.
        $row = ThreadRepository::query()->openPullRequests()->where('repo', $repository->slug)->where('pull_request_number', $this->number)->latest('id')->first()
            ?? new ThreadRepository(['repo' => $repository->slug, 'pull_request_number' => $this->number, 'pull_request_url' => "https://github.com/{$repository->github_full_name}/pull/{$this->number}"]);

        $result = app(PullRequestMerger::class)->attempt($user, $row, $this->headSha, null, bypass: false);
        rescue(fn () => ReviewReads::refreshPull($user, $repository, $this->number));
        RemoteAudience::forUser($user, ['pull', 'draft'])->notify();

        if ($result['outcome'] !== 'merged') {
            throw new ThreadActionRefused($result['outcome'], match ($result['outcome']) {
                'head_moved' => 'There are new commits. Look at them before you merge.',
                'needs_token' => 'Connect your GitHub account to do this as yourself.',
                'blocked' => implode(' ', array_map(fn (array $blocker): string => "{$blocker['label']}: {$blocker['detail']}" . (str_ends_with($blocker['detail'], '.') ? '' : '.'), $result['blockers'])),
                default => $result['reason'] ?? 'GitHub refused the merge.',
            });
        }

        $run->succeed(['method' => $result['method']]);
        PullRequestSync::syncNow($repository, $this->number);
    }
}
