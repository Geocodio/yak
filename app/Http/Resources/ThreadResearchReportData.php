<?php

namespace App\Http\Resources;

use App\Enums\TaskMode;
use App\Models\Artifact;
use App\Models\Thread;
use App\Models\YakTask;
use DOMDocument;
use DOMXPath;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * The newest research report of a thread, summed up for its card and sidebar row: the title, the bottom line, up
 * to three figures and where to read it. The array shape is the source of truth for `ThreadResearchReport` in
 * `resources/js/types/threads.ts`.
 *
 * @phpstan-import-type ThreadMilestone from ThreadMilestonesData
 *
 * @phpstan-type ThreadResearchReport array{title: string, summary: ?string, readingTime: ?string, figures: list<array{label: string, value: string}>, url: string, writtenAt: string, runId: string, afterSequence: int}
 */
final class ThreadResearchReportData
{
    private const int SUMMARY_LIMIT = 240;

    private const int FIGURE_LIMIT = 3;

    /**
     * Null when no research task of the thread has a report.
     *
     * @param  list<ThreadMilestone>  $milestones  the thread's milestones, which say which run wrote the report
     * @return ?ThreadResearchReport
     */
    public static function for(Thread $thread, array $milestones): ?array
    {
        $report = Artifact::query()
            ->where('type', 'research')
            ->whereIn('yak_task_id', $thread->tasks()->where('mode', TaskMode::Research)->select('id'))
            ->with('task')
            ->latest('id')
            ->first();
        $task = $report?->task;

        if ($report === null || $task === null) {
            return null;
        }

        $url = route('artifacts.viewer', ['task' => $task, 'filename' => $report->filename]);
        $milestone = collect($milestones)->first(fn (array $candidate): bool => $candidate['key'] === 'research_report' && str_contains((string) $candidate['url'], $task->public_id));

        if ($milestone === null) {
            return null;
        }

        $parsed = Cache::rememberForever("research-report-summary:{$report->id}", fn (): array => self::parse((string) Storage::disk('artifacts')->get($report->disk_path), $task));

        return [
            ...$parsed,
            'url' => $url,
            'writtenAt' => $report->created_at?->toIso8601String() ?? $task->created_at->toIso8601String(),
            'runId' => $milestone['runId'],
            'afterSequence' => $milestone['afterSequence'],
        ];
    }

    /**
     * Reads the house template's title, bottom line, reading time and figures; a piece the page lacks is left out.
     *
     * @return array{title: string, summary: ?string, readingTime: ?string, figures: list<array{label: string, value: string}>}
     */
    public static function parse(string $html, YakTask $task): array
    {
        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="utf-8" ?>' . $html);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $xpath = new DOMXPath($document);
        $text = fn (string $query): ?string => self::clean($xpath->query($query)?->item(0)?->textContent);

        $title = $text('//header//h1') ?? $text('//h1') ?? $text('//title') ?? Str::limit($task->headline(), 120, '');
        $summary = $text('//*[contains(concat(" ", normalize-space(@class), " "), " bottom-line ")]//p');
        $byline = $xpath->query('//*[contains(concat(" ", normalize-space(@class), " "), " byline ")]/span');
        $readingTime = null;

        foreach ($byline ?: [] as $span) {
            if (preg_match('/\bmin(ute)?s?\b/i', $span->textContent) === 1) {
                $readingTime = self::clean($span->textContent);
            }
        }

        $figures = [];

        foreach ($xpath->query('//dl[contains(concat(" ", normalize-space(@class), " "), " figures ")]/div') ?: [] as $figure) {
            $label = self::clean($xpath->query('dt', $figure)?->item(0)?->textContent);
            $value = $xpath->query('dd', $figure)?->item(0);

            if ($value === null) {
                continue;
            }

            foreach (iterator_to_array($xpath->query('small', $value) ?: []) as $qualifier) {
                $value->removeChild($qualifier);
            }

            $value = self::clean($value->textContent);

            if ($label !== null && $value !== null && count($figures) < self::FIGURE_LIMIT) {
                $figures[] = ['label' => $label, 'value' => $value];
            }
        }

        return [
            'title' => $title,
            'summary' => $summary === null ? null : Str::limit($summary, self::SUMMARY_LIMIT, '...', preserveWords: true),
            'readingTime' => $readingTime,
            'figures' => $figures,
        ];
    }

    private static function clean(?string $text): ?string
    {
        $clean = trim((string) preg_replace('/\s+/u', ' ', (string) $text));

        return $clean === '' ? null : $clean;
    }
}
