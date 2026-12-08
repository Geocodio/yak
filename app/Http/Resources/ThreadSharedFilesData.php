<?php

namespace App\Http\Resources;

use App\Models\Artifact;
use App\Models\Thread;
use Illuminate\Support\Collection;

/**
 * The files Claude made for the person on a thread, oldest first. The array shape below is the source of truth
 * for `SharedFile` in `resources/js/types/threads.ts`. `askedBy` names the requester and the steerers of the run that
 * saved a version (the file's `askedBy` is its latest version's, `firstAskedBy` its first), taken from the page's run summaries so one rule says who
 * a run was for; it is empty when that run shows no attribution or no run is known.
 */
final class ThreadSharedFilesData
{
    /**
     * @return list<array{id: string, name: string, kind: 'report'|'image'|'csv'|'pdf'|'text'|'file', sizeBytes: int, url: string, sharedWithTeam: bool, anchorSequence: ?int, createdAt: string, updatedAt: ?string, askedBy: list<array{id: ?int, name: string, firstName: string, initials: string, avatarUrl: ?string, colour: ?int}>, firstAskedBy: list<array{id: ?int, name: string, firstName: string, initials: string, avatarUrl: ?string, colour: ?int}>, versions: list<array{version: int, anchorSequence: ?int, createdAt: string, sizeBytes: int, askedBy: list<array{id: ?int, name: string, firstName: string, initials: string, avatarUrl: ?string, colour: ?int}>}>}>
     */
    public static function for(Thread $thread): array
    {
        $files = Artifact::query()
            ->shared()
            ->whereIn('yak_task_id', $thread->tasks()->select('id'))
            ->with('versions')
            ->orderBy('id')
            ->get();
        $shared = [];
        $askedByRun = self::askedByRun($thread, $files);

        foreach ($files as $file) {
            $versions = [];
            $firstAskedBy = $file->task_run_id === null ? [] : ($askedByRun[$file->task_run_id] ?? []);
            $latestAskedBy = $firstAskedBy;

            foreach ($file->versions as $version) {
                $latestAskedBy = $version->task_run_id === null ? [] : ($askedByRun[$version->task_run_id] ?? []);
                $versions[] = [
                    'version' => (int) $version->version,
                    'anchorSequence' => $version->anchor_sequence === null ? null : (int) $version->anchor_sequence,
                    'createdAt' => $version->created_at?->toIso8601String() ?? '',
                    'sizeBytes' => (int) $version->size_bytes,
                    'askedBy' => $latestAskedBy,
                ];
            }

            $shared[] = [
                'id' => (string) $file->public_id,
                'name' => $file->filename,
                'kind' => $file->sharedKind(),
                'sizeBytes' => (int) $file->size_bytes,
                'url' => route('shared-files.show', ['publicId' => $file->public_id]),
                'sharedWithTeam' => $file->shared_with_team,
                'anchorSequence' => $file->anchor_sequence === null ? null : (int) $file->anchor_sequence,
                'createdAt' => $file->created_at?->toIso8601String() ?? '',
                'updatedAt' => $file->versions->last()?->created_at?->toIso8601String(),
                'askedBy' => $latestAskedBy,
                'firstAskedBy' => $firstAskedBy,
                'versions' => $versions,
            ];
        }

        return $shared;
    }

    /**
     * The requester and steerers of each run that saved a file or version, by run id.
     *
     * @param  Collection<int, Artifact>  $files
     * @return array<int, list<array{id: ?int, name: string, firstName: string, initials: string, avatarUrl: ?string, colour: ?int}>>
     */
    private static function askedByRun(Thread $thread, Collection $files): array
    {
        $runIds = $files->pluck('task_run_id')->merge($files->flatMap->versions->pluck('task_run_id'))->filter()->unique()->all();

        if ($runIds === [] || ! $thread->hasSharedWork()) {
            return [];
        }

        $askedBy = [];

        foreach (ThreadRunLogData::runs($thread) as $summary) {
            if ($summary['showsAttribution'] && in_array((int) $summary['runId'], $runIds, true)) {
                $askedBy[(int) $summary['runId']] = array_values(array_filter([$summary['requester'], ...$summary['steeredBy']]));
            }
        }

        return $askedBy;
    }
}
