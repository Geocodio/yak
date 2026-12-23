<?php

namespace App\Http\Resources\AutomationBoard;

use App\Enums\AutomationRunState;
use App\Models\Automation;
use App\Models\AutomationMemoryVersion;
use App\Models\AutomationRun;
use App\Models\User;
use App\Services\Automations\AutomationAccess;
use App\Services\Threads\ThreadAccess;

/**
 * What an automation remembers, per repository: the newest version, and whether a run is working and may change it.
 *
 * @phpstan-type MemoryVersion array{number: int, content: string, characters: int, at: string, by: string|null, runId: int|null}
 * @phpstan-type MemoryShape array{
 *     limit: int,
 *     repositories: list<string>,
 *     versions: array<string, MemoryVersion|null>,
 *     lockedBy: array<string, array{runId: int, threadId: string|null}>
 * }
 */
final class BoardMemoryData
{
    public const LIMIT = 8000;

    /** A repository list of an automation for all repositories stays readable: memory of this many is sent. */
    private const MOST_REPOSITORIES = 20;

    /**
     * @return MemoryShape
     */
    public static function for(Automation $automation, User $viewer): array
    {
        $slugs = collect(BoardCardData::repositories($automation, $viewer));
        $access = app(AutomationAccess::class);
        $latest = $access->onlyOpen(AutomationMemoryVersion::query(), 'repository', $viewer)
            ->where('automation_id', $automation->id)
            ->whereIn('id', AutomationMemoryVersion::query()->where('automation_id', $automation->id)->selectRaw('max(id)')->groupBy('repository'))
            ->with(['createdBy', 'run'])
            ->get()
            ->keyBy('repository');
        $slugs = $slugs->merge($latest->keys())->unique()->take(self::MOST_REPOSITORIES)->values();
        $working = $access->openRuns($automation, $viewer)->whereIn('state', [AutomationRunState::Running, AutomationRunState::Waiting])->whereNull('asked_at')->with('thread')->get();
        $threads = app(ThreadAccess::class);

        return [
            'limit' => self::LIMIT,
            'repositories' => array_values($slugs->map(strval(...))->all()),
            'versions' => $slugs->mapWithKeys(fn (string $slug): array => [$slug => ($version = $latest->get($slug)) === null ? null : [
                'number' => $version->number,
                'content' => $version->content,
                'characters' => mb_strlen($version->content),
                'at' => $version->created_at?->toIso8601String() ?? '',
                'by' => $version->automation_run_id === null ? $version->createdBy?->name : null,
                'runId' => $version->automation_run_id,
            ]])->all(),
            'lockedBy' => $slugs->mapWithKeys(function (string $slug) use ($working, $viewer, $threads): array {
                $run = $working->first(fn (AutomationRun $run): bool => $run->repository === null || $run->repository === $slug);

                return $run === null ? [] : [$slug => ['runId' => $run->id, 'threadId' => $run->thread !== null && $threads->canSee($viewer, $run->thread) ? $run->thread->public_id : null]];
            })->all(),
        ];
    }
}
