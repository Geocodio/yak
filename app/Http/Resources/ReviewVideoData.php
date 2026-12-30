<?php

namespace App\Http\Resources;

use App\Models\Artifact;
use App\Models\Repository;
use App\Models\User;
use App\Models\VideoMetric;
use App\Models\YakTask;
use App\Services\Connections\ConnectionSensitivity;
use App\Services\Repositories\RepositoryPeople;
use App\Services\WalkthroughPrSection;

/**
 * The walkthrough of a pull request on its review page. Mirrored by `ReviewVideo` in resources/js/types/review-page.ts.
 */
final class ReviewVideoData
{
    /**
     * Null when the pull request has no video and no screenshots, or this person may not open the files of the thread that
     * made them: the video can show another repository of the thread, or what a sensitive connection answered.
     *
     * @return array{url: ?string, posterUrl: ?string, durationSeconds: float, chapters: list<array{title: string, startSeconds: float}>, screenshots: list<array{url: string, caption: ?string}>}|null
     */
    public static function for(User $viewer, Repository $repository, string $pullRequestUrl): ?array
    {
        $task = YakTask::query()->withoutVisibilityScope()->where('repo', $repository->slug)->where('pr_url', $pullRequestUrl)
            ->whereHas('artifacts', fn ($artifacts) => $artifacts->whereIn('role', ['cut', 'screenshot']))->latest('id')->first();

        if ($task === null) {
            return null;
        }

        $thread = $task->thread()->withoutGlobalScopes()->first();

        if ($thread !== null && ! (app(RepositoryPeople::class)->canSeeThread($viewer, $thread) && app(ConnectionSensitivity::class)->mayOpenFilesOf($thread, $viewer))) {
            return null;
        }

        $cut = $task->artifacts()->cut()->latest('id')->first();
        $thumbnail = $task->artifacts()->thumbnail()->latest('id')->first();

        return [
            'url' => $cut === null ? null : route('walkthroughs.video', $task, absolute: false),
            'posterUrl' => $cut === null ? null : ($thumbnail?->publicUrl() ?? $thumbnail?->signedUrl()),
            'durationSeconds' => (float) (VideoMetric::withoutGlobalScopes()->where('yak_task_id', $task->id)->where('status', VideoMetric::STATUS_RENDERED)->latest('id')->value('duration_seconds') ?? 0.0),
            'chapters' => $cut === null ? [] : array_values(array_map(fn (array $chapter): array => ['title' => $chapter['title'], 'startSeconds' => (float) $chapter['startSeconds']], WalkthroughPrSection::chaptersForTask($task))),
            'screenshots' => array_values($task->artifacts()->role('screenshot')->orderBy('id')->get()->map(fn (Artifact $artifact): array => ['url' => $artifact->publicUrl() ?? $artifact->signedUrl(), 'caption' => $artifact->caption])->all()),
        ];
    }
}
