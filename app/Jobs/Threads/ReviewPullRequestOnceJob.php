<?php

namespace App\Jobs\Threads;

use App\Actions\EnqueuePrReview;
use App\Channels\GitHub\AppService;
use App\Enums\ReviewSkipCode;
use App\Exceptions\ThreadActionRefused;
use App\Models\ActionRun;
use App\Models\Repository;
use App\Models\User;
use App\Services\CoOwner\GitHubWriteAccess;
use App\Services\Threads\ThreadPageRevision;

/**
 * Reviews a pull request once that Yak skipped or that sits in a repository with reviews off, after a person with
 * write access to the repository clicked "Review this PR once". It ignores the one reason the pull request was skipped
 * for and nothing else; the repository's setting does not change.
 */
class ReviewPullRequestOnceJob extends ThreadActionJob
{
    public static function kind(string $repo, int $number): string
    {
        return "review-once:{$repo}#{$number}";
    }

    public function __construct(int $actionRunId, public readonly int $userId, public readonly string $repo, public readonly int $number)
    {
        parent::__construct($actionRunId);
    }

    protected function failureMessage(): string
    {
        return "Yak couldn't start the review. Try again.";
    }

    protected function perform(ActionRun $run): void
    {
        $repository = Repository::query()->where('slug', $this->repo)->first() ?? throw self::refused('Yak does not know this repository.');
        $person = User::query()->findOrFail($this->userId);

        $run->heartbeat('Checking your access on GitHub');

        if (! app(GitHubWriteAccess::class)->hasWriteAccess($repository, $person)) {
            throw self::refused('Only people with write access to the repository can start this review.');
        }

        $run->heartbeat("Loading pull request #{$this->number} from GitHub");
        $pullRequest = app(AppService::class)->getPullRequest((int) config('yak.channels.github.installation_id'), (string) $repository->github_full_name, $this->number);

        if (! isset($pullRequest['head']['sha'])) {
            throw self::refused("GitHub didn't send the pull request.");
        }

        $enqueue = app(EnqueuePrReview::class);
        $reasons = $enqueue->skipCodes($repository, $pullRequest);
        $skip = $reasons[0] ?? null;
        // Only one reason is ignored; a draft, an inactive repository or any second reason refuses the review.
        $refusal = (bool) ($pullRequest['draft'] ?? false) ? ReviewSkipCode::Draft : ($skip === ReviewSkipCode::RepositoryInactive ? $skip : $reasons[1] ?? null);

        if ($refusal !== null) {
            throw self::refused("Yak will not review this pull request: {$refusal->message()}.");
        }

        if ($enqueue->dispatch($repository, $pullRequest, 'full', null, $skip) === null) {
            throw self::refused('A review of this pull request is already queued.');
        }

        ThreadPageRevision::bump($run->subject_id);
    }

    private static function refused(string $sentence): ThreadActionRefused
    {
        return new ThreadActionRefused(ThreadActionRefused::REVIEW_ADDRESS, $sentence, [], 422);
    }
}
