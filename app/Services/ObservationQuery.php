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
     * @param  array{source?: string, reason?: string, until?: ?CarbonInterface, ids?: ?list<int>}  $narrowing  filters of the web page only; `until` keeps what is older than it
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
                ->whereRaw("lower(summary) like ? escape '!'", [$pattern])
                ->orWhereRaw("lower(subject) like ? escape '!'", [$pattern])))
            ->when($reason !== '', fn (Builder $query) => $query->whereIn('kind', ObservationKind::withReason($reason, self::kinds())))
            ->when($narrowing['until'] ?? null, fn (Builder $query, CarbonInterface $until) => $query->where('created_at', '<', $until))
            ->when(isset($narrowing['ids']), fn (Builder $query) => $query->whereIn('id', $narrowing['ids'] ?? []))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE, ['*'], 'page', $page);

        self::withholdHiddenPreviews($observations->getCollection());

        return $observations;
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

        $visible = BranchDeployment::query()
            ->whereIn('id', $previews->map(fn (Observation $observation): int => (int) Str::after((string) $observation->subject, 'deployment:')))
            ->pluck('id')
            ->map(fn (int $id): string => "deployment:{$id}");

        $previews->whereNotIn('subject', $visible)->each(fn (Observation $observation) => $observation->forceFill([
            'summary' => 'The preview failed.',
            'metadata' => null,
            'reference_url' => null,
        ]));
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
