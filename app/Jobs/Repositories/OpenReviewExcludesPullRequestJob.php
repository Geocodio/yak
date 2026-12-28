<?php

namespace App\Jobs\Repositories;

use App\Exceptions\RepositoryActionRefused;
use App\Models\ActionRun;
use App\Models\Repository;
use App\Models\ReviewTuningSuggestion;
use App\Models\User;
use App\Services\ConfigPullRequests;
use App\Services\ReviewTuning\ReviewTuningSuggestions;
use App\Services\YakConfigFiles;

/**
 * Opens the pull request that adds the patterns of a review tuning suggestion to `review.exclude_paths` in a repository's
 * `.yak/config.yml`, for a repository whose filters the file sets. Merging it is the repository's own review.
 */
class OpenReviewExcludesPullRequestJob extends RepositoryActionJob
{
    public const BRANCH = 'yak/review-excludes';

    public function __construct(int $actionRunId, public readonly int $suggestionId, public readonly int $userId)
    {
        parent::__construct($actionRunId);
    }

    public static function kindFor(ReviewTuningSuggestion $suggestion): string
    {
        return "tune-excludes:{$suggestion->id}";
    }

    protected function perform(ActionRun $run, Repository $repository): array
    {
        $suggestion = ReviewTuningSuggestion::query()->findOrFail($this->suggestionId);
        $suggestions = app(ReviewTuningSuggestions::class);
        $config = $repository->storedSettings()->snapshot->data('config.yml');

        if ($suggestion->state !== 'new' || ! is_array($config)) {
            throw new RepositoryActionRefused('Yak cannot read .yak/config.yml of this repository.');
        }

        $run->heartbeat('Writing .yak/config.yml on a new branch');
        $patterns = $suggestions->excludesWith($repository, $suggestion);
        $pullRequest = app(ConfigPullRequests::class)->open(
            $repository,
            self::BRANCH,
            ['.yak/config.yml' => app(YakConfigFiles::class)->withReviewExcludes($config, $patterns)],
            'Skip more paths in Yak reviews',
            "Yak's weekly check of its pull request reviews suggests leaving these paths out of reviews:\n\n- `" . implode("`\n- `", (array) ($suggestion->change['patterns'] ?? [])) . "`\n\n{$suggestion->why}",
            'Skip more paths in Yak reviews',
            true,
        );

        $suggestions->markApplied($suggestion, User::query()->findOrFail($this->userId), $pullRequest['url']);

        return ['number' => $pullRequest['number'], 'url' => $pullRequest['url'], 'created' => $pullRequest['created']];
    }
}
