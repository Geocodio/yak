<?php

namespace App\Http\Resources;

use App\Models\Artifact;
use App\Models\Thread;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Services\Threads\IdeaPages;
use Illuminate\Support\Collection;

/**
 * The files Claude made for the person on a thread, oldest first. The array shape below is the source of truth
 * for `SharedFile` in `resources/js/types/threads.ts`. `askedBy` names the requester and the steerers of the run that
 * saved a version (the file's `askedBy` is its latest version's, `firstAskedBy` its first), taken from the page's run summaries so one rule says who
 * a run was for, and then the authors of the notes in the note sets of that run; it is empty when that run shows no
 * attribution or no run is known. `keptFromVersion` is the first version whose bytes Yak keeps. Only the files of an idea have `page`.
 *
 * @phpstan-import-type IdeaPage from IdeaPages
 */
final class ThreadSharedFilesData
{
    /**
     * @return list<array{id: string, name: string, kind: 'report'|'image'|'video'|'csv'|'pdf'|'text'|'file', sizeBytes: int, url: string, sharedWithTeam: bool, anchorSequence: ?int, createdAt: string, updatedAt: ?string, keptFromVersion: ?int, askedBy: list<array{id: ?int, name: string, firstName: string, initials: string, avatarUrl: ?string, colour: ?int}>, firstAskedBy: list<array{id: ?int, name: string, firstName: string, initials: string, avatarUrl: ?string, colour: ?int}>, versions: list<array{version: int, anchorSequence: ?int, createdAt: string, sizeBytes: int, askedBy: list<array{id: ?int, name: string, firstName: string, initials: string, avatarUrl: ?string, colour: ?int}>}>, page?: IdeaPage}>
     */
    public static function for(Thread $thread): array
    {
        $files = Artifact::query()
            ->shared()
            ->whereIn('yak_task_id', $thread->tasks()->select('id'))
            // The cover is for the Ideas page and is no work to look at here.
            ->when($thread->is_idea, fn ($files) => $files->where('filename', '!=', IdeaData::COVER))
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

            $row = [
                'id' => (string) $file->public_id,
                'name' => $file->filename,
                'kind' => $file->sharedKind(),
                'sizeBytes' => (int) $file->size_bytes,
                'url' => route('shared-files.show', ['publicId' => $file->public_id]),
                'sharedWithTeam' => $file->shared_with_team,
                'anchorSequence' => $file->anchor_sequence === null ? null : (int) $file->anchor_sequence,
                'createdAt' => $file->created_at?->toIso8601String() ?? '',
                'updatedAt' => $file->versions->last()?->created_at?->toIso8601String(),
                'keptFromVersion' => $file->kept_from_version === null ? null : (int) $file->kept_from_version,
                'askedBy' => $latestAskedBy,
                'firstAskedBy' => $firstAskedBy,
                'versions' => $versions,
            ];

            if ($thread->is_idea) {
                $row['page'] = IdeaPages::read($file);
            }

            $shared[] = $row;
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

        foreach (self::decisionPeopleByRun($thread, array_values($runIds)) as $runId => $people) {
            foreach ($people as $person) {
                $askedBy[$runId] ??= [];

                if (! self::isListed($askedBy[$runId], $person)) {
                    $askedBy[$runId][] = $person;
                }
            }
        }

        foreach (self::noteAuthorsByRun($thread, array_keys($askedBy)) as $runId => $authors) {
            foreach ($authors as $author) {
                if (! self::isListed($askedBy[$runId], $author)) {
                    $askedBy[$runId][] = $author;
                }
            }
        }

        return $askedBy;
    }

    /**
     * @param  list<array{id: ?int, name: string, firstName: string, initials: string, avatarUrl: ?string, colour: ?int}>  $people
     * @param  array{id: ?int, name: string, firstName: string, initials: string, avatarUrl: ?string, colour: ?int}  $candidate
     */
    private static function isListed(array $people, array $candidate): bool
    {
        return collect($people)->contains(fn (array $person): bool => $candidate['id'] !== null ? $person['id'] === $candidate['id'] : $person['name'] === $candidate['name']);
    }

    /**
     * The two requesters of a decision, for each run that built its variants or settled them: the request of such a
     * run carries the decision's card, which names the first and the second requester. Two queries, the cards and the
     * users behind them, whatever the number of runs.
     *
     * @param  list<int>  $runIds
     * @return array<int, list<array{id: ?int, name: string, firstName: string, initials: string, avatarUrl: ?string, colour: ?int}>>
     */
    private static function decisionPeopleByRun(Thread $thread, array $runIds): array
    {
        $cards = ThreadTurnMessage::query()->whereIn('task_run_id', $runIds)->whereNotNull('decision')->orderBy('id')->get(['task_run_id', 'decision'])
            ->filter(fn (ThreadTurnMessage $message): bool => in_array($message->decision['role'] ?? null, ['both', 'pick', 'mix'], true));

        if ($cards->isEmpty()) {
            return [];
        }

        $users = User::query()->whereKey($cards->flatMap(fn (ThreadTurnMessage $message): array => [$message->decision['firstUserId'] ?? null, $message->decision['secondUserId'] ?? null])->filter()->unique()->all())->get()->keyBy('id');
        $resolve = PersonRefData::resolver($thread);
        $people = [];

        foreach ($cards as $message) {
            $card = $message->decision;

            if ($card === null) {
                continue;
            }

            foreach ([[$card['firstUserId'], $card['firstName']], [$card['secondUserId'], $card['secondName']]] as [$userId, $name]) {
                $person = $resolve($userId === null ? null : $users->get($userId), $name, $userId);

                if ($person !== null) {
                    $people[(int) $message->task_run_id][] = $person;
                }
            }
        }

        return $people;
    }

    /**
     * The people whose notes a run answered, in the order of the notes, by run id. Two queries: the note sets of the
     * runs, and the users behind them.
     *
     * @param  list<int>  $runIds
     * @return array<int, list<array{id: ?int, name: string, firstName: string, initials: string, avatarUrl: ?string, colour: ?int}>>
     */
    private static function noteAuthorsByRun(Thread $thread, array $runIds): array
    {
        if ($runIds === []) {
            return [];
        }

        $sets = ThreadTurnMessage::query()->whereIn('task_run_id', $runIds)->whereNotNull('note_set')->orderBy('id')->get(['task_run_id', 'note_set']);

        if ($sets->isEmpty()) {
            return [];
        }

        $notes = $sets->flatMap(fn (ThreadTurnMessage $message): array => array_map(fn (array $note): array => [$message->task_run_id, $note], $message->note_set['notes'] ?? []));
        $users = User::query()->whereKey($notes->map(fn (array $pair): ?int => $pair[1]['authorUserId'])->filter()->unique()->all())->get()->keyBy('id');
        $resolve = PersonRefData::resolver($thread);
        $authors = [];

        foreach ($notes as [$runId, $note]) {
            $author = $resolve($users->get($note['authorUserId']), $note['authorName'], $note['authorUserId']);

            if ($author !== null) {
                $authors[(int) $runId][] = $author;
            }
        }

        return $authors;
    }
}
