<?php

namespace App\Http\Controllers\Reviews;

use App\Http\Controllers\Controller;
use App\Http\Resources\ActionRunData;
use App\Http\Resources\PullRequestThreadHoldData;
use App\Http\Resources\ReviewPageData;
use App\Http\Resources\ReviewVideoData;
use App\Models\Repository;
use App\Models\User;
use App\Services\Reviews\App\ReviewCopies;
use App\Services\Reviews\ReviewDrafts;
use App\Services\Reviews\ReviewIssues;
use App\Services\Reviews\ReviewQueue;
use App\Services\Reviews\ReviewReads;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * One pull request with everything a reviewer needs, ending in one review on GitHub. A repository that the person cannot
 * open answers 404, like one that does not exist.
 */
class ReviewController extends Controller
{
    public function show(Request $request, string $repoSlug, int $number, ReviewIssues $issues): Response
    {
        [$user, $repository] = self::resolve($request, $repoSlug);
        $isRetry = $request->boolean('retry');
        $url = "https://github.com/{$repository->github_full_name}/pull/{$number}";

        return Inertia::render('Reviews/Show', [
            'repository' => fn (): array => ['slug' => $repository->slug, 'name' => $repository->name, 'fullName' => $repository->github_full_name, 'isPublic' => $repository->isPublicOnGitHub()],
            'number' => $number,
            'url' => $url,
            'pull' => fn (): array => ReviewPageData::pull($user, $repository, $number, $isRetry),
            'draft' => fn (): array => ReviewPageData::draft($user, $repository, $number, ReviewDrafts::find($user, $repository, $number)),
            'issues' => fn (): array => $issues->for($user, $repository, $number, ReviewReads::knownPull($user, $repository, $number), $isRetry),
            'yakReview' => fn (): ?array => ReviewPageData::yakReview($user, $repository, $number),
            'video' => fn (): ?array => ReviewVideoData::for($user, $repository, $url),
            // The page asks for a running copy as soon as it opens, so it must know first that copies are on.
            'hasRunningCopy' => ReviewCopies::isEnabled() && $repository->is_active,
            'reviewers' => fn (): array => ReviewQueue::reviewers($user, $repository, array_values(array_filter([ReviewReads::knownPull($user, $repository, $number)['author']['login'] ?? null, $user->github_login]))),
            'next' => fn (): ?array => ReviewQueue::next($user, $repository, $number),
            'threadUrl' => fn (): ?string => PullRequestThreadHoldData::for($repository->slug, $number, $user)['threadUrl'],
            'actionRuns' => fn (): array => self::runs($user, $repository, $number),
        ]);
    }

    /**
     * @return array{0: User, 1: Repository}
     */
    public static function resolve(Request $request, string $repoSlug): array
    {
        // Pages about a pull request know the name on GitHub, which can differ from the slug.
        $repository = Repository::findBySlugOrAlias($repoSlug) ?? Repository::query()->where('github_full_name', $repoSlug)->first();
        abort_if($repository === null || $repository->is_workspace, 404);

        return [$request->user() ?? abort(401), $repository];
    }

    /**
     * The runs of this page by what they do, without the ones of an earlier visit.
     *
     * @return array<string, array<string, mixed>>
     */
    private static function runs(User $user, Repository $repository, int $number): array
    {
        $runs = [];

        foreach (['submit', 'ask', 'merge', 'link-issue'] as $action) {
            $kind = "review.{$action}:{$repository->id}:{$number}";
            $run = ActionRunData::forKinds($user, [$kind], 10)[$kind] ?? null;

            if ($run !== null) {
                $runs[$action] = $run;
            }
        }

        return $runs;
    }
}
