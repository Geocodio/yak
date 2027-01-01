<?php

namespace App\Services\Push\Widgets;

use App\Enums\ThreadListFilter;
use App\Models\User;
use App\Services\Threads\NeedsYouCount;
use App\Services\Threads\NeedsYouTasks;
use App\Services\Threads\ThreadList;

/**
 * What a person's widgets show, as one hash: the needs-you count, the needs-you rows and the public ids of every running thread.
 * It reads the same list and count as `GET threads?filter=mine` and the badge, so the widget and the badge never disagree.
 */
final class WidgetFingerprint
{
    public static function for(User $user): string
    {
        return self::snapshot($user)['widget'];
    }

    /**
     * The widget view, and the needs-you rows alone (id and reason of each, so a swap with the same count differs) for the Mac menu bar.
     *
     * @return array{widget: string, needsYou: string}
     */
    public static function snapshot(User $user): array
    {
        $list = ThreadList::for($user, ThreadListFilter::Mine, withReviewCount: false, withReviewWork: false);
        $running = [];
        $needy = [];

        foreach ([...$list['starred'], ...$list['needsYou'], ...$list['threads']] as $row) {
            foreach ([$row, ...$row['children']] as $thread) {
                if ($thread['status'] === 'running') {
                    $running[] = $thread['id'];
                }

                if (($thread['needsYouReason'] ?? null) !== null) {
                    $needy[] = $thread['id'] . ':' . $thread['needsYouReason'];
                }
            }
        }

        foreach (NeedsYouTasks::for($user) as $item) {
            $needy[] = $item['taskId'] . ':' . $item['needsYouReason'];
        }

        sort($running);
        sort($needy);

        return [
            'widget' => hash('sha256', json_encode([
                'needsYouCount' => NeedsYouCount::for($user, $list['needsYouCount']),
                'needsYou' => $needy,
                'running' => $running,
            ], JSON_THROW_ON_ERROR)),
            'needsYou' => hash('sha256', json_encode($needy, JSON_THROW_ON_ERROR)),
        ];
    }
}
