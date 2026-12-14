<?php

namespace App\Http\Resources;

use App\Enums\TaskMode;
use App\Models\Artifact;
use App\Models\Thread;
use App\Models\YakTask;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * The research reports of a thread, each summed up for its card, the newest also for its sidebar row: the title, the bottom line, up
 * to three figures and where to read it. The array shape is the source of truth for `ThreadResearchReport` in
 * `resources/js/types/threads.ts`.
 *
 * @phpstan-import-type ThreadMilestone from ThreadMilestonesData
 *
 * @phpstan-type ReportEntry array{title: string, summary: ?string, readingTime: ?string, figures: list<array{label: string, value: string}>, url: string, writtenAt: string, runId: string, afterSequence: int}
 * @phpstan-type ThreadResearchReport array{title: string, summary: ?string, readingTime: ?string, figures: list<array{label: string, value: string}>, url: string, writtenAt: string, runId: string, afterSequence: int, earlier: list<ReportEntry>}
 */
final class ThreadResearchReportData
{
    private const int SUMMARY_LIMIT = 240;

    private const int FIGURE_LIMIT = 3;

    /**
     * The newest report, with the ones before it in `earlier`, oldest first. Null when no research task of the thread
     * has a report.
     *
     * @param  list<ThreadMilestone>  $milestones  the thread's milestones, which say which run wrote each report
     * @return ?ThreadResearchReport
     */
    public static function for(Thread $thread, array $milestones): ?array
    {
        $runs = collect($milestones)->where('key', 'research_report')->keyBy('url');
        $reports = Artifact::query()
            ->researchReports()
            ->whereIn('yak_task_id', $thread->tasks()->where('mode', TaskMode::Research)->select('id'))
            ->with('task')
            ->orderBy('id')
            ->get()
            ->keyBy('yak_task_id')
            ->sortBy('id')
            ->map(fn (Artifact $report): ?array => self::entry($report, $runs))
            ->filter()
            ->values()
            ->all();
        $newest = array_pop($reports);

        return $newest === null ? null : [...$newest, 'earlier' => array_values($reports)];
    }

    /**
     * Null when the run that wrote the report has no events yet, so the report has no place in the conversation.
     *
     * @param  Collection<string, ThreadMilestone>  $runs  the report milestones by their url
     * @return ?ReportEntry
     */
    private static function entry(Artifact $report, Collection $runs): ?array
    {
        $task = $report->task;

        if ($task === null) {
            return null;
        }

        $url = route('artifacts.viewer', ['task' => $task, 'filename' => $report->filename]);
        $milestone = $runs[$url] ?? null;

        if ($milestone === null) {
            return null;
        }

        $parsed = Cache::rememberForever("research-report-summary:{$report->id}", fn (): array => self::parse((string) Storage::disk('artifacts')->get($report->disk_path), $task));

        return [
            ...$parsed,
            'url' => $url,
            'writtenAt' => $report->created_at?->toIso8601String() ?? $task->created_at?->toIso8601String() ?? now()->toIso8601String(),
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
        $elements = fn (string $query, ?DOMElement $context = null): array => array_values(array_filter(
            iterator_to_array($xpath->query($query, $context) ?: []),
            fn (mixed $node): bool => $node instanceof DOMElement,
        ));
        $text = fn (string $query, ?DOMElement $context = null): ?string => self::clean(($elements($query, $context)[0] ?? null)?->textContent);

        $title = $text('//header//h1') ?? $text('//h1') ?? $text('//title') ?? Str::limit($task->headline(), 120, '');
        $summary = $text('//*[contains(concat(" ", normalize-space(@class), " "), " bottom-line ")]//p');
        $readingTime = null;

        foreach ($elements('//*[contains(concat(" ", normalize-space(@class), " "), " byline ")]/span') as $span) {
            if (preg_match('/\bmin(ute)?s?\b/i', $span->textContent) === 1) {
                $readingTime = self::clean($span->textContent);
            }
        }

        $figures = [];

        foreach ($elements('//dl[contains(concat(" ", normalize-space(@class), " "), " figures ")]/div') as $figure) {
            $label = $text('dt', $figure);
            $value = $elements('dd', $figure)[0] ?? null;

            if ($value === null) {
                continue;
            }

            foreach ($elements('small', $value) as $qualifier) {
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
