<?php

namespace App\Services\Teleport;

use App\Enums\RepositoryRole;
use App\Enums\TeleportState;
use App\Enums\TurnMessageKind;
use App\Exceptions\TeleportError;
use App\Jobs\PrepareTeleportUpJob;
use App\Models\Device;
use App\Models\Repository;
use App\Models\SessionFile;
use App\Models\Teleport;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\ThreadTurnMessage;
use App\Models\YakTask;
use App\Services\ClaudeAccounts\ClaudeAccountResolver;
use App\Services\Threads\ThreadTurns;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Teleport up, last step: check the upload, claim the teleport and queue the job that verifies the push, prepares the
 * sandbox and moves ownership. The request answers at once; the CLI polls the teleport.
 */
class TeleportUpCompleter
{
    private const CONTINUE_AGENTS_TEXT = 'Continue the subagents that moved here with the session.';

    public function __construct(
        private readonly ClaudeAccountResolver $accounts,
        private readonly OwnershipMover $mover,
        private readonly HeldEventDelivery $held,
    ) {}

    /**
     * @param  array<string, mixed>  $validated
     * @return array{status: int, body: array<string, mixed>}
     */
    public function complete(Device $device, Teleport $teleport, array $validated): array
    {
        $teleport->touchCall();

        switch ($teleport->state) {
            case TeleportState::Completed:
            case TeleportState::Preparing:
                return $this->respond($teleport);
            case TeleportState::Failed:
                throw new TeleportError('teleport_failed', (string) $teleport->failure_message, 409, ['code' => $teleport->failure_code, 'message' => $teleport->failure_message]);
            case TeleportState::Cancelled:
                throw new TeleportError('teleport_cancelled', 'This teleport was cancelled.');
            case TeleportState::Expired:
                throw new TeleportError('teleport_expired', 'This teleport expired. Start it again.', 409, ['minutes' => (int) config('yak.teleport.expiry_minutes')]);
            default:
                break;
        }

        $thread = Thread::query()->withoutGlobalScopes()->findOrFail($teleport->thread_id);
        $pushed = $this->pushedBranches($thread, $validated['repos']);
        $this->verifySession($thread, (string) $teleport->session_id);

        if (! $this->claim($teleport, $thread, $validated, $pushed)) {
            return $this->respond($teleport->refresh());
        }

        dispatch(new PrepareTeleportUpJob($teleport->id));

        return $this->respond($teleport->refresh());
    }

    /**
     * Steps e and f: deliver held events and move ownership, then start the first turn.
     */
    public function finish(Teleport $teleport, string $sandboxState): void
    {
        $thread = Thread::query()->withoutGlobalScopes()->findOrFail($teleport->thread_id);
        $deliverHeld = (bool) ($teleport->payload['deliver_held_events'] ?? true);
        $heldMessage = $deliverHeld ? $this->held->firstMessageFor($thread) : null;
        $agents = $teleport->payload['agents'] ?? [];
        $prompt = collect([self::continueAgentsPrompt($agents), $heldMessage, $teleport->message])->filter(fn (?string $part): bool => filled($part))->implode("\n\n");

        $this->mover->toYak($thread, $teleport);
        app(TeleportWorktrees::class)->forgetReplaced($thread);

        $turnStarted = false;

        if ($prompt !== '') {
            $shownText = $teleport->message ?: ($agents === [] ? null : collect([self::CONTINUE_AGENTS_TEXT, $heldMessage])->filter()->implode("\n\n"));
            $turnStarted = $this->startTurn($thread, $teleport, $prompt, $shownText);

            if (! $turnStarted) {
                $this->keepForNextTurn($thread, $teleport, $agents);
            }
        }

        $delivered = $turnStarted && $heldMessage !== null ? $this->held->markDelivered($thread) : 0;

        $teleport->forceFill(['payload' => [...($teleport->payload ?? []), 'result' => [
            'sandbox_state' => $sandboxState,
            'turn_started' => $turnStarted,
            'held_events_delivered' => $delivered,
        ], 'uploaded_files' => $this->uploadedFiles($thread, (string) $teleport->session_id)]])->save();
    }

    /**
     * A subagent goes on only when Claude writes to it, so Claude gets the list. One whose worktree is gone would go on
     * in the checkout of the thread, next to the others, so Claude starts it again instead.
     *
     * @param  list<array{id: string, description?: string|null, restart?: bool|null}>  $agents
     */
    private static function continueAgentsPrompt(array $agents): ?string
    {
        if ($agents === []) {
            return null;
        }

        $restarted = collect($agents)->filter(fn (array $agent): bool => (bool) ($agent['restart'] ?? false));
        $continued = collect($agents)->reject(fn (array $agent): bool => (bool) ($agent['restart'] ?? false));
        $list = fn (Collection $some): string => $some->map(fn (array $agent): string => "- {$agent['id']}" . (filled($agent['description'] ?? null) ? ' (' . Str::squish((string) $agent['description']) . ')' : ''))->implode("\n");
        $parts = ['This session moved from a computer to this sandbox. Its running subagents were stopped in the middle of their work for the move.'];

        if ($continued->isNotEmpty()) {
            $parts[] = "Continue every one of these now, in this order:\n\n{$list($continued)}";
            $parts[] = 'Use SendMessage with the id as `to`, and tell it that the session moved, that the call that was refused can run now, and to go on where it stopped. A subagent that worked in its own git worktree finds it at the same path. That worktree exists only in this sandbox, so bring its work into the branch of this thread when the subagent is done.';
        }

        if ($restarted->isNotEmpty()) {
            $parts[] = "The git worktree of each of these did not come along. Do not send them a message: they would work in the checkout of this thread. Start each one again with the Agent tool, with the same task and `isolation: \"worktree\"`. When another subagent had started it, tell that subagent to do so. The new worktree exists only in this sandbox, so bring its work into the branch of this thread when the subagent is done:\n\n{$list($restarted)}";
        }

        return implode("\n\n", $parts);
    }

    /**
     * @return list<array{rel_path: string, length: int, sha256: ?string}>
     */
    private function uploadedFiles(Thread $thread, string $sessionId): array
    {
        return array_values(SessionFile::query()->where(['thread_id' => $thread->id, 'session_id' => $sessionId])->orderBy('rel_path')->get()
            ->map(fn (SessionFile $file): array => ['rel_path' => $file->rel_path, 'length' => (int) $file->length, 'sha256' => $file->sha256])
            ->all());
    }

    /**
     * Only context repos and the workspace, which has no git history, may omit branch and head_sha. The pushed branches are checked on GitHub later, in the prepare job.
     *
     * @param  list<array<string, mixed>>  $repos
     * @return list<array{repo: string, branch: string, head_sha: string}>
     */
    private function pushedBranches(Thread $thread, array $repos): array
    {
        $pushed = [];
        $contextRepos = ThreadRepository::query()
            ->where('thread_id', $thread->id)
            ->where('role', RepositoryRole::Context)
            ->pluck('repo')
            ->map(fn (string $repo): string => strtolower($repo))
            ->all();

        foreach ($repos as $entry) {
            if (blank($entry['branch'] ?? null) || blank($entry['head_sha'] ?? null)) {
                if (in_array(strtolower((string) $entry['repo']), [...$contextRepos, Repository::WORKSPACE_SLUG], true)) {
                    continue;
                }

                throw new TeleportError('push_not_visible', "{$entry['repo']} needs a pushed branch and head_sha.", 409, ['repo' => $entry['repo']]);
            }

            $name = strtolower((string) $entry['repo']);
            $repository = Repository::query()->whereRaw('LOWER(github_full_name) = ?', [$name])->first()
                ?? Repository::query()->whereRaw('LOWER(slug) = ?', [$name])->first();

            if ($repository !== null && $repository->default_branch === $entry['branch']) {
                throw new TeleportError('default_branch_not_allowed', 'Teleport never pushes the default branch.', 409, ['repo' => $entry['repo'], 'branch' => $entry['branch']]);
            }

            $pushed[] = ['repo' => $entry['repo'], 'branch' => $entry['branch'], 'head_sha' => $entry['head_sha']];
        }

        return $pushed;
    }

    private function verifySession(Thread $thread, string $sessionId): void
    {
        $file = SessionFile::query()->where(['thread_id' => $thread->id, 'session_id' => $sessionId, 'rel_path' => $sessionId . '.jsonl'])->first();

        if ($file === null || $file->sha256 === null || $file->sha256 !== $file->checkpoint_sha256) {
            throw new TeleportError('session_incomplete', 'The session was not uploaded completely.');
        }
    }

    /**
     * Fixes the account and branch, then moves the teleport to preparing. False when another call won.
     *
     * @param  array<string, mixed>  $validated
     * @param  list<array{repo: string, branch: string, head_sha: string}>  $pushed
     */
    private function claim(Teleport $teleport, Thread $thread, array $validated, array $pushed): bool
    {
        $heads = array_column($pushed, 'head_sha', 'repo');

        return DB::transaction(function () use ($teleport, $thread, $validated, $heads, $pushed): bool {
            $locked = Teleport::query()->lockForUpdate()->findOrFail($teleport->id);

            if ($locked->state !== TeleportState::Open) {
                return false;
            }

            $lockedThread = Thread::query()->withoutGlobalScopes()->lockForUpdate()->findOrFail($thread->id);

            if ($lockedThread->claude_account_id === null) {
                $resolved = $this->accounts->forNewThread($teleport->user, $lockedThread->repo, null, null);
                $account = $resolved->account ?? throw new TeleportError('no_claude_account', 'No Claude account is available for this thread.', 409);
                $lockedThread->forceFill(['claude_account_id' => $account->id, 'model' => $resolved->model, 'effort' => $resolved->effort]);
            }

            $primary = $this->entryOfThreadRepo($lockedThread, $validated['repos']) ?? $this->firstEntryUnlessPublic($validated['repos']);
            $lockedThread->branch ??= $primary['branch'] ?? null;
            TeleportWorktrees::track($lockedThread, $validated);
            $lockedThread->save();

            foreach ($validated['repos'] as $entry) {
                ThreadRepository::query()
                    ->where('thread_id', $lockedThread->id)
                    ->whereRaw('LOWER(repo) = ?', [strtolower((string) $entry['repo'])])
                    ->update(['branch' => $entry['branch'] ?? null]);
            }

            $locked->forceFill([
                'state' => TeleportState::Preparing,
                'branch_heads' => $heads,
                'message' => $validated['message'] ?? null,
                'payload' => [...($locked->payload ?? []), 'pushed_branches' => $pushed, 'deliver_held_events' => (bool) ($validated['deliver_held_events'] ?? true), 'agents' => $validated['agents'] ?? [], 'worktrees' => $validated['worktrees'] ?? [], 'prepare_started_at' => now()->toIso8601String()],
            ])->save();
            $teleport->setRawAttributes($locked->getAttributes(), true);

            return true;
        });
    }

    /**
     * The entry for the repository that the thread works in, found by name whatever its place in the list.
     *
     * @param  list<array<string, mixed>>  $repos
     * @return array<string, mixed>|null
     */
    private function entryOfThreadRepo(Thread $thread, array $repos): ?array
    {
        $names = array_filter([strtolower($thread->repo), strtolower((string) Repository::query()->where('slug', $thread->repo)->value('github_full_name'))]);

        return array_find($repos, fn (array $entry): bool => in_array(strtolower((string) $entry['repo']), $names, true));
    }

    /**
     * The first entry of an upload that does not hold the thread's repo, unless it is public: a public repo never
     * gives its branch to a thread.
     *
     * @param  list<array<string, mixed>>  $repos
     * @return array<string, mixed>|null
     */
    private function firstEntryUnlessPublic(array $repos): ?array
    {
        $name = strtolower((string) ($repos[0]['repo'] ?? ''));
        $repository = Repository::query()->whereRaw('LOWER(github_full_name) = ?', [$name])->first() ?? Repository::query()->whereRaw('LOWER(slug) = ?', [$name])->first();

        return $repository?->isPublicOnGitHub() === true ? null : ($repos[0] ?? null);
    }

    private function startTurn(Thread $thread, Teleport $teleport, string $prompt, ?string $shownText): bool
    {
        try {
            $task = YakTask::query()->where('thread_id', $thread->id)->orderBy('id')->firstOrFail();
            app(ThreadTurns::class)->start($task, $prompt, $teleport->user, null, shownText: $shownText, sendKey: $teleport->id);

            return true;
        } catch (Throwable $exception) {
            Log::warning('The first turn after teleport up did not start', ['thread' => $thread->id, 'error' => $exception->getMessage()]);

            // A turn that exists has the prompt already, and the sweep of waiting turns starts it later.
            // The key tells it from a turn that somebody else started at the same moment.
            return ThreadTurnMessage::query()->where('send_key', $teleport->id)->where('kind', TurnMessageKind::Prompt)->exists();
        }
    }

    /**
     * Nothing else would tell Claude about the subagents or the person's message: the list goes along with whatever
     * turn starts next, and the message waits in the queue of the thread. The list names no author, so it holds the
     * checked ids only and none of the text that the computer sent.
     *
     * @param  list<array{id: string, description?: string|null, restart?: bool|null}>  $agents
     */
    private function keepForNextTurn(Thread $thread, Teleport $teleport, array $agents): void
    {
        rescue(function () use ($thread, $teleport, $agents): void {
            $turns = app(ThreadTurns::class);
            $agentsPrompt = self::continueAgentsPrompt(array_map(fn (array $agent): array => ['id' => $agent['id'], 'restart' => (bool) ($agent['restart'] ?? false)], $agents));

            if ($agentsPrompt !== null) {
                $turns->steer($thread, $agentsPrompt, null, null);
            }

            $message = $teleport->message ?: ($agentsPrompt === null ? null : self::CONTINUE_AGENTS_TEXT);

            if ($message !== null) {
                $turns->steer($thread, $message, $teleport->user, null, source: 'thread', isQueueOnly: true);
            }
        });
    }

    /**
     * @return list<array{repo: string, role: string, status: string, reason: ?string}>
     */
    private function sandboxRepos(Teleport $teleport): array
    {
        $report = $teleport->payload['sandbox_repos'] ?? [];

        if ($report === []) {
            return [];
        }

        $roles = ThreadRepository::query()->where('thread_id', $teleport->thread_id)->get()->keyBy(fn (ThreadRepository $repository): string => strtolower($repository->repo));
        $repos = [];

        foreach ($teleport->payload['repos'] ?? [] as $requested) {
            $repository = $roles->get(strtolower((string) $requested['repo']));
            $entry = $repository?->role === RepositoryRole::Primary ? ['status' => 'ready', 'reason' => null] : ($report[$repository?->repo] ?? null);

            if ($repository !== null && $entry !== null) {
                $repos[] = ['repo' => $repository->repo, 'role' => $repository->role->value, 'status' => $entry['status'], 'reason' => $entry['reason']];
            }
        }

        return $repos;
    }

    /**
     * @return array{status: int, body: array<string, mixed>}
     */
    private function respond(Teleport $teleport): array
    {
        if ($teleport->state === TeleportState::Failed) {
            throw new TeleportError('teleport_failed', (string) $teleport->failure_message, 409, ['code' => $teleport->failure_code, 'message' => $teleport->failure_message]);
        }

        if ($teleport->state !== TeleportState::Completed) {
            $body = ['teleport' => $teleport->toApi()];

            if (($teleport->payload['waiting_for_slot'] ?? false) === true) {
                $body['message'] = 'Yak has no free sandbox right now. Waiting for one before the thread moves.';
            }

            return ['status' => 202, 'body' => $body];
        }

        $result = $teleport->payload['result'] ?? [];
        $sandboxState = $result['sandbox_state'] ?? 'ready';

        return ['status' => 200, 'body' => [
            'teleport' => $teleport->toApi(),
            'ownership' => 'yak',
            'sandbox' => array_filter([
                'state' => $sandboxState,
                'repos' => $this->sandboxRepos($teleport),
            ], fn (mixed $value, string $key): bool => $key !== 'repos' || $value !== [], ARRAY_FILTER_USE_BOTH),
            // Null while the first turn is still being started: ownership moves just before it.
            'turn_started' => $result['turn_started'] ?? null,
            'held_events_delivered' => (int) ($result['held_events_delivered'] ?? 0),
            'marker' => [
                'thread_id' => $teleport->thread_id,
                'teleport_id' => $teleport->id,
                'owner' => 'yak',
                'thread_url' => route('threads.show', ['thread' => Thread::publicIdForKey($teleport->thread_id)]),
            ],
        ]];
    }
}
