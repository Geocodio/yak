<?php

namespace App\Services\Reviews\App;

use App\Actions\EnqueuePrReview;
use App\Channels\GitHub\AppService;
use App\Exceptions\ReviewCopyRefused;
use App\Models\Repository;

/** Reads a pull request on GitHub before its code runs in a sandbox. Only a queued job calls it. */
class ReviewPullRequest
{
    public function __construct(private readonly AppService $github, private readonly EnqueuePrReview $reviews) {}

    /**
     * The code of a branch is not trusted. So a copy starts only for a pull request that Yak itself may review: no fork,
     * and an author who can write to the repository.
     *
     * @return array{headSha: string, baseSha: string, title: string}
     *
     * @throws ReviewCopyRefused
     */
    public function read(Repository $repository, int $number): array
    {
        $pullRequest = $this->github->getPullRequestOrFail((int) config('yak.channels.github.installation_id'), Repository::githubNameFor($repository->slug), $number)
            ?? throw new ReviewCopyRefused('closed', 'GitHub does not have this pull request.');

        if (($pullRequest['state'] ?? 'open') !== 'open') {
            throw new ReviewCopyRefused('closed', 'This pull request is closed, so its copies are gone.');
        }

        if ($repository->opensFromFork($pullRequest)) {
            throw new ReviewCopyRefused('refused', 'This pull request comes from a fork. Yak does not run the code of a fork.');
        }

        if ($this->reviews->originSkipCodes($repository, $pullRequest) !== []) {
            throw new ReviewCopyRefused('refused', 'Yak runs only the code of people who can write to this repository on GitHub, and it does not see that for this author.');
        }

        return [
            'headSha' => $this->sha(data_get($pullRequest, 'head.sha')),
            'baseSha' => $this->sha(data_get($pullRequest, 'base.sha')),
            'title' => (string) ($pullRequest['title'] ?? ''),
        ];
    }

    /** The commit goes into a shell command of the preview, so only a commit gets through. */
    private function sha(mixed $value): string
    {
        return is_string($value) && preg_match('/^[0-9a-f]{40,64}$/', $value) === 1 ? $value : throw new ReviewCopyRefused('refused', 'GitHub gave no commit for this pull request.');
    }
}
