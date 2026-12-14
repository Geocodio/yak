<?php

namespace App\Http\Resources;

use App\Enums\TaskStatus;
use App\Enums\ThreadStatus;
use App\Models\YakTask;
use Illuminate\Support\Str;

/**
 * What became of the thread that an observation opened or pointed at. Only for a task the viewer may see.
 * The array shape is the source of truth for `ObservationThread` in `resources/js/types/observations.ts`.
 */
final class ObservationThreadData
{
    private const int FINDING_LENGTH = 180;

    /**
     * @return array{
     *     url: ?string,
     *     state: string,
     *     pullRequest: ?array{number: ?int, url: string},
     *     finding: ?string,
     *     openedAt: ?string,
     *     pullRequestOpenedAt: ?string,
     *     mergedAt: ?string,
     *     finishedAt: ?string,
     * }
     */
    public static function from(YakTask $task, ?string $url): array
    {
        return [
            'url' => $url,
            'state' => self::state($task),
            'pullRequest' => $task->pr_url === null ? null : ['number' => $task->pullRequestNumber(), 'url' => $task->pr_url],
            'finding' => self::finding($task),
            'openedAt' => $task->created_at?->toIso8601String(),
            'pullRequestOpenedAt' => $task->pr_opened_at?->toIso8601String(),
            'mergedAt' => $task->pr_merged_at?->toIso8601String(),
            'finishedAt' => ($task->pr_closed_at ?? $task->completed_at)?->toIso8601String(),
        ];
    }

    /**
     * The task needs its `thread` loaded without the visibility scope when many are read at once.
     *
     * @return 'merged'|'review'|'declined'|'closed'|'answer'|'approval'|'ci'|'working'|'finished'|'failed'|'stopped'
     */
    public static function state(YakTask $task): string
    {
        if ($task->pr_merged_at !== null) {
            return 'merged';
        }

        if ($task->prIsOpen()) {
            return 'review';
        }

        if ($task->pr_closed_at !== null) {
            return 'declined';
        }

        // A closed thread's task keeps its active status, but nobody works on it.
        if (in_array($task->status->value, TaskStatus::activeValues(), true) && $task->thread?->status === ThreadStatus::Closed) {
            return 'closed';
        }

        return match ($task->status) {
            TaskStatus::AwaitingClarification => 'answer',
            TaskStatus::AwaitingCoOwner => 'approval',
            TaskStatus::AwaitingCi => 'ci',
            TaskStatus::Pending, TaskStatus::Running, TaskStatus::Retrying => 'working',
            TaskStatus::Success => 'finished',
            TaskStatus::Failed => 'failed',
            TaskStatus::Expired, TaskStatus::Cancelled => 'stopped',
        };
    }

    /**
     * The first sentences of the task's own summary, as plain text.
     */
    private static function finding(YakTask $task): ?string
    {
        $summary = (string) preg_replace('/^```.*?^```\s*$/ms', '', (string) $task->result_summary);
        $paragraph = collect(preg_split('/\R\s*\R/', $summary) ?: [])
            ->map(fn (string $block): string => trim((string) preg_replace('/^#{1,6}\s.*$/m', '', $block)))
            ->first(fn (string $block): bool => $block !== '');

        if ($paragraph === null) {
            return null;
        }

        $text = html_entity_decode(strip_tags(Str::inlineMarkdown($paragraph, ['html_input' => 'strip', 'allow_unsafe_links' => false])), ENT_QUOTES | ENT_HTML5);
        $text = Str::squish($text);
        $sentences = preg_split('/(?<=[.!?])\s+(?=[A-Z])/', $text) ?: [$text];
        $finding = array_shift($sentences);

        foreach ($sentences as $sentence) {
            if (mb_strlen("{$finding} {$sentence}") > self::FINDING_LENGTH) {
                break;
            }

            $finding .= " {$sentence}";
        }

        if ($finding === '') {
            return null;
        }

        $short = Str::limit($finding, self::FINDING_LENGTH, '', preserveWords: true);

        return $short === $finding ? $finding : rtrim($short, ' .,;:') . '…';
    }
}
