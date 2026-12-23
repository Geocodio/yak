<?php

namespace App\Http\Resources\AutomationBoard;

use App\Enums\AutomationRunState;
use App\Models\Automation;
use App\Models\AutomationMemoryVersion;
use App\Models\AutomationReading;
use App\Models\AutomationRun;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Services\Automations\AutomationAccess;
use App\Services\Automations\AutomationCost;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * What an automation did in the last 14 days, the numbers it recorded, the pull requests of its threads, and what it cost.
 * These load after the boxes of the board: counting and charting are not needed to draw them.
 *
 * @phpstan-type CountsShape array{days: int, runs: int, wentOn: int, stopped: int, started: int, pullRequests: int, merged: int, open: int, closed: int, asked: int, memoryRuns: int, memoryPeople: list<string>}
 * @phpstan-type SeriesShape array{name: string, unit: string|null, points: list<array{at: string, value: float, runId: int|null}>}
 * @phpstan-type MarkerShape array{number: int, title: string|null, url: string|null, state: string, at: string}
 * @phpstan-type ValueShape array{series: list<SeriesShape>, markers: list<MarkerShape>}
 * @phpstan-type CostShape array{month: float|null, byRun: array<int, float|null>}
 */
final class BoardValueData
{
    public const DAYS = 14;

    private const POINTS_SHOWN = 120;

    private const MARKERS_SHOWN = 60;

    /**
     * @return CountsShape
     */
    public static function counts(Automation $automation, User $viewer): array
    {
        $since = CarbonImmutable::now()->subDays(self::DAYS);
        $runs = app(AutomationAccess::class)->openRuns($automation, $viewer)->where('created_at', '>=', $since)->get(['id', 'state', 'asked_at']);
        $rows = self::pullRequests($automation, $viewer, $since);
        $memory = app(AutomationAccess::class)->onlyOpen(AutomationMemoryVersion::query(), 'repository', $viewer)->where('automation_id', $automation->id)->where('created_at', '>=', $since)->with('createdBy')->get();

        return [
            'days' => self::DAYS,
            'runs' => $runs->count(),
            'wentOn' => $runs->filter(fn (AutomationRun $run): bool => $run->state !== AutomationRunState::Skipped)->count(),
            'stopped' => $runs->filter(fn (AutomationRun $run): bool => $run->state === AutomationRunState::Skipped)->count(),
            'started' => Thread::query()->withoutGlobalScopes()->whereIn('started_by_run_id', $runs->pluck('id'))->count(),
            'pullRequests' => $rows->count(),
            'merged' => $rows->where('pull_request_state', 'merged')->count(),
            'open' => $rows->filter(fn (ThreadRepository $row): bool => ! in_array($row->pull_request_state, ['merged', 'closed'], true))->count(),
            'closed' => $rows->where('pull_request_state', 'closed')->count(),
            'asked' => $runs->whereNotNull('asked_at')->count(),
            'memoryRuns' => $memory->whereNotNull('automation_run_id')->pluck('automation_run_id')->unique()->count(),
            'memoryPeople' => array_values($memory->whereNull('automation_run_id')->map(fn (AutomationMemoryVersion $version): ?string => $version->createdBy?->name)->filter()->unique()->all()),
        ];
    }

    /**
     * @return ValueShape
     */
    public static function value(Automation $automation, User $viewer): array
    {
        $readings = $automation->readings()->where(fn ($open) => $open->whereNull('automation_run_id')->orWhereIn('automation_run_id', app(AutomationAccess::class)->openRuns($automation, $viewer)->select('id')))->latest('id')->limit(self::POINTS_SHOWN * 3)->get()->reverse()->groupBy('name');
        $series = $readings->sortByDesc(fn ($group): int => $group->count())->take(3)->map(fn ($group, $name): array => [
            'name' => (string) $name,
            'unit' => $group->last()?->unit,
            'points' => array_values($group->take(-self::POINTS_SHOWN)->map(fn (AutomationReading $reading): array => ['at' => $reading->created_at?->toIso8601String() ?? '', 'value' => (float) $reading->value, 'runId' => $reading->automation_run_id])->all()),
        ])->values()->all();

        return [
            'series' => array_values($series),
            'markers' => array_values(self::pullRequests($automation, $viewer, null, self::MARKERS_SHOWN, true)->map(fn (ThreadRepository $row): array => [
                'number' => (int) $row->pull_request_number,
                'title' => $row->pull_request_title,
                'url' => $row->pull_request_url,
                'state' => $row->pull_request_state === 'merged' || $row->pull_request_state === 'closed' ? $row->pull_request_state : 'open',
                'at' => ($row->pull_request_closed_at ?? $row->created_at)?->toIso8601String() ?? '',
            ])->sortBy('at')->all()),
        ];
    }

    /**
     * What the runs cost, for the person it acts for and admins only. Null for anyone else, and while nothing is known.
     *
     * @return CostShape|null
     */
    public static function cost(Automation $automation, User $viewer): ?array
    {
        $cost = app(AutomationCost::class);

        if (! $cost->visibleTo($viewer, $automation)) {
            return null;
        }

        return [
            'month' => $cost->forMonth($automation, CarbonImmutable::now()),
            'byRun' => $cost->forRuns(array_values(app(AutomationAccess::class)->openRuns($automation, $viewer)->latest('id')->limit(BoardRunsData::RUNS_SHOWN)->pluck('id')->map(fn ($id): int => (int) $id)->all())),
        ];
    }

    /**
     * The pull requests of the threads that its runs started. With a limit, the newest ones by the moment drawn.
     *
     * @return Collection<int, ThreadRepository>
     */
    private static function pullRequests(Automation $automation, User $viewer, ?CarbonImmutable $since, ?int $limit = null, bool $onlyOpenThreads = false): Collection
    {
        $started = Thread::query()->withoutGlobalScopes()->whereIn('started_by_run_id', app(AutomationAccess::class)->openRuns($automation, $viewer)->select('id'));

        // A title or link of a pull request only goes to a person who may open its thread; a count needs no viewer.
        // The visibility check is a subquery so a private thread costs no query of its own.
        if ($onlyOpenThreads) {
            $started->visibleTo($viewer);
        }

        return ThreadRepository::query()->whereIn('thread_id', $started->select('id'))->whereNotNull('pull_request_number')
            ->when($since !== null, fn ($query) => $query->where('created_at', '>=', $since))
            ->when($limit !== null, fn ($query) => $query->orderByRaw('coalesce(pull_request_closed_at, created_at) desc')->orderByDesc('id')->limit($limit))
            ->get();
    }
}
