<?php

namespace App\Http\Resources;

use App\Models\ThreadRepository;
use App\Models\VideoMetric;
use App\Models\YakTask;

/**
 * Props of Walkthroughs/Show. Mirrored by resources/js/types/walkthroughs.ts.
 *
 * Only the pull request's own facts leave here: the video shows code every
 * reviewer can already read in the diff, so nothing from the thread
 * (title, messages, people) is included.
 */
final class WalkthroughPageData
{
    /**
     * @return array{title: string, videoUrl: string, posterUrl: ?string, pullRequestUrl: ?string, durationLabel: ?string}
     */
    public static function for(YakTask $task, bool $isVisibleToViewer): array
    {
        $metrics = $isVisibleToViewer ? VideoMetric::query() : VideoMetric::withoutGlobalScopes();
        $seconds = (float) ($metrics->where('yak_task_id', $task->id)
            ->where('status', VideoMetric::STATUS_RENDERED)
            ->latest('id')->value('duration_seconds') ?? 0.0);
        $thumbnail = $task->artifacts()->thumbnail()->latest('id')->first();

        return [
            'title' => self::title($task),
            'videoUrl' => route('walkthroughs.video', $task),
            'posterUrl' => $thumbnail?->publicUrl(),
            'pullRequestUrl' => $task->pr_url,
            'durationLabel' => $seconds > 0 ? intdiv((int) round($seconds), 60) . ':' . str_pad((string) ((int) round($seconds) % 60), 2, '0', STR_PAD_LEFT) : null,
        ];
    }

    private static function title(YakTask $task): string
    {
        $title = $task->pr_url === null ? '' : trim((string) ThreadRepository::query()
            ->where('thread_id', $task->thread_id)
            ->where('pull_request_url', $task->pr_url)
            ->value('pull_request_title'));

        if ($title !== '') {
            return $title;
        }

        $number = $task->pullRequestNumber();

        return $number === null ? 'Walkthrough' : "Pull request #{$number}";
    }
}
