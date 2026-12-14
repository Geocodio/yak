<?php

namespace App\Services;

use App\Http\Resources\ObservationThreadData;
use App\Models\Observation;
use App\Models\YakTask;
use App\Support\ObservationKind;
use Illuminate\Support\Collection;

/**
 * The last seven days of observations in numbers: how many per hour, why Yak took no action, and what became of the
 * threads it opened. The threads count only those the viewer may see.
 */
final class ObservationWeek
{
    /** @var Collection<int, Observation>|null */
    private ?Collection $rows = null;

    /** @var array<int, string>|null */
    private ?array $states = null;

    public function __construct(private readonly string $repo, private readonly string $source) {}

    /**
     * The array shape is the source of truth for `ObservationWeek` in `resources/js/types/observations.ts`.
     *
     * @return array{
     *     hours: list<array{at: string, acted: int, declined: int}>,
     *     acted: int,
     *     declined: int,
     *     reasons: list<array{reason: string, label: string, count: int}>,
     *     threads: list<array{state: string, count: int}>,
     * }
     */
    public function summary(): array
    {
        $acted = $this->rows()->where('outcome', Observation::OUTCOME_ACTED);
        $declined = $this->rows()->where('outcome', '!=', Observation::OUTCOME_ACTED);

        return [
            'hours' => array_values($this->rows()
                ->groupBy(fn (Observation $row): string => $row->created_at->copy()->startOfHour()->toIso8601String())
                ->map(fn (Collection $hour, string $at): array => [
                    'at' => $at,
                    'acted' => $hour->where('outcome', Observation::OUTCOME_ACTED)->count(),
                    'declined' => $hour->where('outcome', '!=', Observation::OUTCOME_ACTED)->count(),
                ])
                ->sortKeys()->all()),
            'acted' => $acted->count(),
            'declined' => $declined->count(),
            'reasons' => array_values($declined
                ->groupBy(fn (Observation $row): string => ObservationKind::of($row)->label)
                ->map(fn (Collection $group, string $label): array => [
                    'reason' => ObservationKind::of($group->firstOrFail())->reason(),
                    'label' => $label,
                    'count' => $group->count(),
                ])
                ->sortByDesc('count')->all()),
            'threads' => array_values(collect($this->states())
                ->countBy()
                ->map(fn (int $count, string $state): array => ['state' => $state, 'count' => $count])
                ->sortByDesc('count')->all()),
        ];
    }

    /**
     * The observations of this week whose thread is in the given state.
     *
     * @return list<int>
     */
    public function idsWithThread(string $state): array
    {
        return array_keys($this->states(), $state, true);
    }

    /**
     * @return array<int, string> thread state by observation id
     */
    private function states(): array
    {
        if ($this->states !== null) {
            return $this->states;
        }

        $acted = $this->rows()->where('outcome', Observation::OUTCOME_ACTED)->whereNotNull('yak_task_id');
        $tasks = YakTask::query()
            ->whereIn('id', $acted->pluck('yak_task_id')->unique()->values()->all())
            ->with(['thread' => fn ($thread) => $thread->withoutGlobalScopes()])
            ->get()
            ->keyBy('id');

        $this->states = [];

        foreach ($acted as $row) {
            $task = $tasks->get($row->yak_task_id);

            if ($task !== null) {
                $this->states[$row->id] = ObservationThreadData::state($task);
            }
        }

        return $this->states;
    }

    /**
     * @return Collection<int, Observation>
     */
    private function rows(): Collection
    {
        return $this->rows ??= ObservationQuery::within($this->repo, $this->source)
            ->where('created_at', '>=', now()->subDays(6)->startOfDay())
            ->get(['id', 'kind', 'outcome', 'yak_task_id', 'created_at']);
    }
}
