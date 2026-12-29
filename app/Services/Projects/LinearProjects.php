<?php

namespace App\Services\Projects;

use App\Channels\Linear\LinearIssueClient;
use App\DataTransferObjects\LinearProjectSnapshot;
use App\Enums\ProjectMoveState;
use App\Enums\ThreadStatus;
use App\Exceptions\ThreadActionRefused;
use App\Models\LinearOauthConnection;
use App\Models\Project;
use App\Models\Thread;
use App\Models\ThreadLinearIssue;
use App\Models\User;
use App\Services\Remote\RemoteAudience;
use App\Services\Remote\RemoteRead;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * The Linear projects that a project of Yak can belong to, and the link between the two. No request waits on Linear: the
 * list comes from {@see RemoteRead}.
 *
 * @phpstan-import-type FetchedData from RemoteRead
 *
 * @phpstan-type JoinedThreads array{batch: string, joined: int, opened: int} `opened` were private before
 * @phpstan-type LinearProjectRow array{id: string, name: string, url: string|null, statusType: string|null}
 */
class LinearProjects
{
    private const string FAILING_KEY = 'linear-projects:failing-since';

    private const int FRESH_SECONDS = 300;

    public function __construct(private readonly ProjectMoves $moves) {}

    public static function recordFailure(): void
    {
        Cache::add(self::FAILING_KEY, now()->toIso8601String());
    }

    public static function recordAnswer(): void
    {
        Cache::forget(self::FAILING_KEY);
    }

    public function isConnected(): bool
    {
        return LinearOauthConnection::active() !== null;
    }

    /** Since when Linear does not answer, or null while it does. */
    public static function failingSince(): ?CarbonImmutable
    {
        $since = Cache::get(self::FAILING_KEY);

        return is_string($since) && LinearOauthConnection::active() !== null ? CarbonImmutable::parse($since) : null;
    }

    /**
     * The open Linear projects that everyone in the workspace can see; null when Linear is not connected.
     *
     * @return FetchedData|null
     */
    public function read(User $viewer, bool $isRetry = false): ?array
    {
        $connection = LinearOauthConnection::active();

        if ($connection === null) {
            return null;
        }

        $key = "linear-projects:{$connection->id}";
        $audience = RemoteAudience::forUser($viewer, ['linear']);
        $fetcher = static fn (): array => array_values(array_map(
            fn (LinearProjectSnapshot $project): array => $project->toArray(),
            array_filter(app(LinearIssueClient::class)->projectsOrFail(), fn (LinearProjectSnapshot $project): bool => $project->isUsable()),
        ));

        $fetched = RemoteRead::read($key, self::FRESH_SECONDS, $fetcher, $audience);

        if ($isRetry && $fetched['state'] === 'unreachable') {
            RemoteRead::retry($key, $fetched);
            $fetched = RemoteRead::read($key, self::FRESH_SECONDS, $fetcher, $audience);
        }

        return $fetched;
    }

    /** A project of the list as Yak last read it. */
    public function find(User $viewer, string $linearProjectId): ?LinearProjectSnapshot
    {
        /** @var list<LinearProjectRow> $rows */
        $rows = $this->read($viewer)['data'] ?? [];
        $row = array_find($rows, fn (array $row): bool => $row['id'] === $linearProjectId);

        return $row === null ? null : LinearProjectSnapshot::fromArray($row);
    }

    /**
     * Links the project to a Linear project. The open threads without a project whose newest ticket is in it join, as
     * {@see ProjectMoves::joinByLink()} says.
     *
     * @return JoinedThreads
     *
     * @throws ThreadActionRefused when either side has another link
     */
    public function link(Project $project, LinearProjectSnapshot $linear, User $actor): array
    {
        $other = Project::query()->where('linear_project_id', $linear->id)->first();

        if ($other !== null && $other->id !== $project->id) {
            throw ThreadActionRefused::because(ThreadActionRefused::PROJECT_CHANGED, "\"{$linear->name}\" in Linear belongs to the project \"{$other->name}\" already.");
        }

        if ($project->linear_project_id !== null && $project->linear_project_id !== $linear->id) {
            throw ThreadActionRefused::because(ThreadActionRefused::PROJECT_CHANGED, "\"{$project->name}\" is linked to \"{$project->linear_name}\" already.");
        }

        $project->update(['linear_project_id' => $linear->id, 'linear_name' => $linear->name, 'linear_url' => $linear->url, 'linear_status_type' => $linear->statusType, 'linear_number' => null]);

        return $this->bringThreadsIn($project, $actor);
    }

    public function unlink(Project $project): void
    {
        $project->update(['linear_project_id' => null, 'linear_name' => null, 'linear_url' => null, 'linear_status_type' => null, 'linear_number' => null]);
    }

    /**
     * @param  string|null  $batch  the batch of a move that belongs to the same press
     * @return JoinedThreads
     */
    public function bringThreadsIn(Project $project, User $actor, ?string $batch = null): array
    {
        $batch ??= (string) Str::uuid();
        $joined = 0;
        $opened = 0;

        $rows = ThreadLinearIssue::query()
            ->where('linear_project_id', $project->linear_project_id)
            ->whereIn('thread_id', Thread::query()->withoutGlobalScopes()->where('status', ThreadStatus::Open)->whereNull('project_id')->select('id'))
            ->whereNotExists(fn ($later) => $later->selectRaw('1')->from('thread_linear_issues as later')->whereColumn('later.thread_id', 'thread_linear_issues.thread_id')->whereColumn('later.id', '>', 'thread_linear_issues.id'))
            ->with('thread')
            ->get();

        foreach ($rows as $row) {
            $move = $this->moves->joinByLink($row->threadOrFail(), $project, $actor, $row->identifier, $batch);
            $joined += $move?->state === ProjectMoveState::Done ? 1 : 0;
            $opened += $move?->state === ProjectMoveState::Done && $move->was_private ? 1 : 0;
        }

        return ['batch' => $batch, 'joined' => $joined, 'opened' => $opened];
    }
}
