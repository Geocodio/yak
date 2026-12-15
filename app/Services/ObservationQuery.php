<?php

namespace App\Services;

use App\Models\BranchDeployment;
use App\Models\Observation;
use App\Services\PreviewRepair\PreviewFailureReporter;
use App\Services\Threads\ThreadList;
use App\Support\ObservationKind;
use App\Support\ObservationSource;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * The observations list for the web and the app: filtered rows, newest first, and the repositories to filter by.
 */
class ObservationQuery
{
    public const PER_PAGE = 50;

    /**
     * @param  array{source?: string, reason?: string, until?: ?CarbonInterface, ids?: ?list<int>, foldFollowUps?: bool}  $narrowing  filters of the web page only; `until` keeps what is older than it; `foldFollowUps` leaves out the rows that {@see self::followUps()} attaches to their opened thread
     * @return LengthAwarePaginator<int, Observation>
     */
    public static function page(?string $repo, ?string $outcome, ?int $page = null, ?string $search = null, array $narrowing = []): LengthAwarePaginator
    {
        $pattern = $search !== null && trim($search) !== '' ? ThreadList::likePattern(trim($search)) : null;
        $reason = $narrowing['reason'] ?? '';

        /** @var LengthAwarePaginator<int, Observation> $observations */
        $observations = self::within($repo, $narrowing['source'] ?? '')
            ->when(
                in_array($outcome, [Observation::OUTCOME_ACTED, Observation::OUTCOME_DECLINED], true),
                fn (Builder $query) => $query->where('outcome', $outcome),
            )
            ->when($pattern !== null, fn (Builder $query) => $query->where(fn (Builder $query) => $query
                ->where(fn (Builder $query) => $query
                    ->whereRaw("lower(summary) like ? escape '!'", [$pattern])
                    ->where(fn (Builder $query) => $query
                        ->where('source', '!=', PreviewFailureReporter::SOURCE)
                        ->orWhereIn('subject', self::visiblePreviews(Observation::query()->where('source', PreviewFailureReporter::SOURCE)->distinct()->pluck('subject')))))
                ->orWhereRaw("lower(subject) like ? escape '!'", [$pattern])))
            ->when($reason !== '', fn (Builder $query) => $query->whereIn('kind', ObservationKind::withReason($reason, self::kinds())))
            ->when($narrowing['foldFollowUps'] ?? false, fn (Builder $query) => $query->whereNot(fn (Builder $query) => $query
                ->where('outcome', Observation::OUTCOME_DECLINED)
                ->whereNotNull('yak_task_id')
                ->whereExists(self::openedThreads($narrowing['source'] ?? '', 'observations'))))
            ->when($narrowing['until'] ?? null, fn (Builder $query, CarbonInterface $until) => $query->where('created_at', '<', $until))
            ->when(isset($narrowing['ids']), fn (Builder $query) => $query->whereIn('id', $narrowing['ids'] ?? []))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE, ['*'], 'page', $page);

        self::withholdHiddenPreviews($observations->getCollection());

        return $observations;
    }

    /**
     * The rows where Yak opened a thread, about the same task as the row of `$followUpTable` and no later than it.
     *
     * @return Builder<Observation>
     */
    private static function openedThreads(string $source, string $followUpTable): Builder
    {
        return Observation::query()
            ->from('observations as opened')
            ->selectRaw('1')
            ->where('opened.outcome', Observation::OUTCOME_ACTED)
            ->whereColumn('opened.yak_task_id', "{$followUpTable}.yak_task_id")
            ->whereColumn('opened.created_at', '<=', "{$followUpTable}.created_at")
            ->when($source !== '', fn (Builder $query) => $query->whereIn('opened.source', ObservationSource::sourcesIn($source)));
    }

    /**
     * The rows where Yak took no action on a thread it had opened, newest first, by the id of the row that opened it.
     * A row belongs to the latest opening row that is no newer than it.
     *
     * @param  Collection<int, Observation>  $openings
     * @return array<int, Collection<int, Observation>>
     */
    public static function followUps(Collection $openings): array
    {
        $openings = $openings->where('outcome', Observation::OUTCOME_ACTED)->whereNotNull('yak_task_id');

        if ($openings->isEmpty()) {
            return [];
        }

        $declined = Observation::query()
            ->where('outcome', Observation::OUTCOME_DECLINED)
            ->whereIn('yak_task_id', $openings->pluck('yak_task_id')->unique())
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();

        self::withholdHiddenPreviews($declined);

        // Every opening row of these tasks, also those on other pages, so a row goes to the opening it follows and no other.
        $allOpenings = Observation::query()
            ->where('outcome', Observation::OUTCOME_ACTED)
            ->whereIn('yak_task_id', $openings->pluck('yak_task_id')->unique())
            ->get(['id', 'yak_task_id', 'created_at']);
        $shownIds = $openings->pluck('id')->flip();
        $attached = [];

        foreach ($declined as $followUp) {
            $parent = $allOpenings
                ->where('yak_task_id', $followUp->yak_task_id)
                ->where('created_at', '<=', $followUp->created_at)
                ->sortByDesc('created_at')
                ->first();

            if ($parent !== null && $shownIds->has($parent->id)) {
                $attached[$parent->id] ??= new Collection;
                $attached[$parent->id]->push($followUp);
            }
        }

        return $attached;
    }

    /**
     * Keeps a failed preview's branch, error and link from a person who may not see the preview: its thread is private.
     * A preview that no longer exists counts as hidden, because nothing tells whose it was.
     *
     * @param  Collection<int, Observation>  $observations
     */
    private static function withholdHiddenPreviews(Collection $observations): void
    {
        $previews = $observations->where('source', PreviewFailureReporter::SOURCE);

        if ($previews->isEmpty()) {
            return;
        }

        $previews->whereNotIn('subject', self::visiblePreviews($previews->pluck('subject')))->each(fn (Observation $observation) => $observation->forceFill([
            'summary' => 'The preview failed.',
            'metadata' => null,
            'reference_url' => null,
        ]));
    }

    /**
     * The subjects, such as `deployment:12`, whose preview the viewer may see.
     *
     * @param  Collection<int, ?string>  $subjects
     * @return list<string>
     */
    private static function visiblePreviews(Collection $subjects): array
    {
        return array_values(BranchDeployment::query()
            ->whereIn('id', $subjects->map(fn (?string $subject): int => (int) Str::after((string) $subject, 'deployment:'))->unique())
            ->pluck('id')
            ->map(fn (int $id): string => "deployment:{$id}")
            ->all());
    }

    /**
     * @return Builder<Observation>
     */
    public static function within(?string $repo, string $source): Builder
    {
        return Observation::query()
            ->when($repo !== null && $repo !== '', fn (Builder $query) => $query->where('repo', $repo))
            ->when($source !== '', fn (Builder $query) => $query->whereIn('source', ObservationSource::sourcesIn($source)));
    }

    /**
     * @return list<string>
     */
    private static function kinds(): array
    {
        return array_values(Observation::query()->distinct()->pluck('kind')->all());
    }

    /**
     * @return list<string>
     */
    public static function repos(): array
    {
        /** @var list<string> $repos */
        $repos = Observation::query()
            ->whereNotNull('repo')
            ->distinct()
            ->pluck('repo')
            ->sort()
            ->values()
            ->all();

        return $repos;
    }
}
