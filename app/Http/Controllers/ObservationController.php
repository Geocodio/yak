<?php

namespace App\Http\Controllers;

use App\Http\Resources\ObservationData;
use App\Models\Observation;
use App\Models\Repository;
use App\Models\YakTask;
use App\Services\ObservationQuery;
use App\Services\ObservationWeek;
use App\Support\ObservationSource;
use App\Support\ObservationStory;
use App\Support\TaskPageUrl;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Inertia\Response;
use Inertia\ScrollProp;

class ObservationController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $filters = self::filters($request);
        $week = new ObservationWeek($filters['repo'], $filters['source']);

        return Inertia::render('Observations/Index', [
            'observations' => fn () => $this->paginated($filters, $week),
            'week' => fn () => $week->summary(),
            'filters' => [
                ...$filters,
                'options' => fn () => [
                    'repos' => array_values(array_diff(ObservationQuery::repos(), ['unknown'])),
                    'sources' => ObservationSource::options(),
                ],
            ],
        ]);
    }

    /**
     * The filters of the address. A value that cannot be read is dropped, so an old or cut link still opens the page.
     *
     * @return array{repo: string, outcome: string, source: string, reason: string, thread: string, until: string, search: string}
     */
    private static function filters(Request $request): array
    {
        $until = $request->string('until')->toString();

        return [
            'repo' => $request->string('repo')->toString(),
            'outcome' => $request->string('outcome')->toString(),
            'source' => $request->string('source')->toString(),
            'reason' => $request->string('reason')->toString(),
            'thread' => $request->string('thread')->toString(),
            'until' => preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d+)?Z$/', $until) === 1 && strtotime($until) !== false ? $until : '',
            'search' => $request->string('search')->limit(100, '')->toString(),
        ];
    }

    /**
     * @param  array{repo: string, outcome: string, source: string, reason: string, thread: string, until: string, search: string}  $filters
     * @return ScrollProp<LengthAwarePaginator<int, array<string, mixed>>>
     */
    private function paginated(array $filters, ObservationWeek $week): ScrollProp
    {
        // Only the plain timeline nests rows under the thread they follow; a filter or a search shows every row by itself.
        $foldsFollowUps = $filters['outcome'] === '' && $filters['reason'] === '' && $filters['thread'] === '' && $filters['search'] === '';
        $page = ObservationQuery::page($filters['repo'], $filters['outcome'], search: $filters['search'], narrowing: [
            'source' => $filters['source'],
            'reason' => $filters['reason'],
            'until' => $filters['until'] === '' ? null : CarbonImmutable::parse($filters['until'])->setTimezone(config('app.timezone')),
            'ids' => $filters['thread'] === '' ? null : $week->idsWithThread($filters['thread']),
            'foldFollowUps' => $foldsFollowUps,
        ]);

        $followUps = $foldsFollowUps ? ObservationQuery::followUps($page->getCollection()) : [];
        $shown = $page->getCollection()->concat(collect($followUps)->flatMap(fn (array $group): Collection => $group['rows']));

        /** @var array<int, int> $taskIds */
        $taskIds = $shown->pluck('yak_task_id')->filter()->unique()->values()->all();
        $tasks = $taskIds === [] ? [] : YakTask::query()->whereIn('id', $taskIds)->with(['thread' => fn ($thread) => $thread->withoutGlobalScopes()])->get()->keyBy('id')->all();
        $taskUrls = TaskPageUrl::forVisibleTaskIds($taskIds);
        $previewBranches = ObservationStory::previewBranches($shown);
        $ciSystems = Repository::query()->whereIn('slug', $shown->pluck('repo')->filter()->unique())->pluck('ci_system', 'slug')->all();
        $mapped = $page->through(fn (Observation $observation): array => ObservationData::from($observation, $tasks, $taskUrls, $previewBranches, $ciSystems, $followUps[$observation->id] ?? null));

        return Inertia::scroll($mapped)->matchOn('data.id');
    }
}
