<?php

namespace App\Mcp\Tools;

use App\DataTransferObjects\PendingExistingWork;
use App\DataTransferObjects\TurnSpeaker;
use App\Enums\EffortLevel;
use App\Enums\RepositoryRole;
use App\Enums\TaskMode;
use App\Enums\ThreadSource;
use App\Enums\ThreadVisibility;
use App\Jobs\Threads\StartSeparateThreadJob;
use App\Mcp\ThreadTarget;
use App\Mcp\ToolCaller;
use App\Mcp\ToolRefused;
use App\Models\ClaudeAccount;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\ClaudeAccounts\ClaudeModelCatalog;
use App\Services\CoOwner\OutsideText;
use App\Services\Repositories\RepositoryPeople;
use App\Services\Stacks\BriefFiles;
use App\Services\Threads\ExistingWork\ExistingWorkResolver;
use App\Services\Threads\ExistingWork\ResolveExistingWork;
use App\Services\Threads\Secrets\ThreadSecrets;
use App\Services\Threads\SeparateThreadCard;
use App\Services\Threads\ThreadAccountUnavailable;
use App\Services\Threads\ThreadStarter;
use App\Services\Threads\ThreadTurns;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('create_thread')]
#[Description('Start a new, separate Yak thread in the name of the person who asks, with the options of the new-thread form. It is for independent work: it does not belong to the thread or session that starts it, and nothing comes back. Inside a Yak thread, use it only when the words of a person ask for a new or separate thread. For a piece of the work of this thread, use spawn_thread, which is the default when a person asks for another thread. When you are not sure which one they mean, ask them. Write `description` as the full request: the thread sees nothing else of this conversation. `mode` change edits code and opens a pull request; research only reads and answers. `repo` is the main repository as owner/name; `repositories` adds more, each with role changes or context. `visibility` team or private; without it, the default of the person. A thread that starts from a private thread is always private. `files` names files of the shared folder of this thread that go along as copies. `claude_account` is the name or id of one of their accounts or a shared one; leave out `claude_account`, `model` and `effort` to use their defaults. `branch` or `pull_request` continues existing work in `repo`. Answers with the id and link of the new thread.')]
class CreateThread extends YakTool
{
    public function __construct(
        private readonly ThreadStarter $starter,
        private readonly ExistingWorkResolver $existingWork,
    ) {}

    /**
     * The build of an idea is a sub-thread of it, and a setup run only reads.
     */
    public function hiddenIn(Thread $thread): bool
    {
        return $thread->isChild() || $thread->is_idea || $thread->is_automation_setup;
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'description' => $schema->string()->required(),
            'repo' => $schema->string()->required(),
            'mode' => $schema->string()->enum(['change', 'research'])->default('change'),
            'repositories' => $schema->array()->items($schema->object([
                'repo' => $schema->string()->required(),
                'role' => $schema->string()->enum(['changes', 'context'])->required(),
            ])),
            'visibility' => $schema->string()->enum(['team', 'private']),
            'claude_account' => $schema->string(),
            'model' => $schema->string(),
            'effort' => $schema->string()->enum(['low', 'medium', 'high', 'xhigh', 'max']),
            'branch' => $schema->string(),
            'pull_request' => $schema->integer(),
            'files' => $schema->array()->items($schema->string())->description('Only from inside a Yak thread: the exact name of each file in your shared folder that the new thread needs. It gets a copy of each. In a public repository a file can end up in public: name only what may be public.'),
        ];
    }

    protected function run(Request $request, ToolCaller $caller): Response
    {
        $person = $caller->requirePerson();
        $from = $caller->thread;

        if ($from !== null) {
            $this->assertPersonAsked($from, $person);
            $this->assertStaysInPublicRepository($from, $request);
        }

        $repository = Repository::findBySlugOrAlias((string) $request->get('repo'));

        $people = app(RepositoryPeople::class);

        // A repository that the person cannot open on GitHub answers like one that does not exist.
        if ($repository?->is_active !== true || ! $people->canSee($person, $repository)) {
            // The people who read this thread may not know every repository of the person.
            if ($from !== null) {
                throw new ToolRefused("There is no active repository by that name that {$person->name} can open.");
            }

            $slugs = Repository::selectable()->where('is_active', true)->tap(fn (Builder $query) => $people->scopeRepositories($query, $person))->orderBy('slug')->pluck('slug')->implode(', ');

            throw new ToolRefused("No active repository by that name. Pick one of: {$slugs}.");
        }

        $validated = Validator::make($request->all(), [
            'description' => ['required', 'string', 'min:3', 'max:10000'],
            'mode' => ['nullable', 'in:change,research'],
            'repositories' => ['nullable', 'array', 'max:10'],
            'repositories.*.repo' => ['required', 'string', 'max:255', 'distinct', Rule::notIn([$repository->slug])],
            'repositories.*.role' => ['required', Rule::in([RepositoryRole::Changes->value, RepositoryRole::Context->value])],
            'visibility' => ['nullable', Rule::enum(ThreadVisibility::class)],
            'claude_account' => ['nullable', 'string'],
            'model' => ['nullable', 'string', ClaudeModelCatalog::rule()],
            'effort' => ['nullable', Rule::enum(EffortLevel::class)],
            'branch' => ['nullable', 'string', 'max:255', 'prohibits:pull_request'],
            'pull_request' => ['nullable', 'integer', 'min:1', 'max:2147483647'],
        ])->validate();

        $files = BriefFiles::names($request->get('files'));

        if ($from !== null && app(ThreadSecrets::class)->bringsUnknownKey(implode("\n", [$validated['description'], ...$files]), $from, null)) {
            throw new ToolRefused('The description or the name of a file holds a key that a person shared with this thread, and a new thread may not have it. Take the key out. The new thread can ask the person for it.');
        }

        if ($files !== [] && $from === null) {
            throw new ToolRefused('files works only from inside a Yak thread.');
        }

        // The runner can send a call again when its answer was lost, and that must not start a second thread.
        $sendKey = $from === null || $caller->callId === null ? null : md5("{$from->id}:{$caller->callId}");
        $existing = $sendKey === null ? null : Thread::query()->withoutGlobalScopes()->where('created_by_user_id', $person->id)->where('send_key', $sendKey)->first();

        if ($existing !== null) {
            return $this->started($existing, $from);
        }

        $pullRequest = isset($validated['pull_request']) ? (int) $validated['pull_request'] : null;
        $branch = $validated['branch'] ?? null;
        $this->existingWork->precheck($repository->slug, $pullRequest, $branch);
        $continues = $pullRequest === null && $branch === null ? null : new PendingExistingWork($pullRequest, $branch);

        // The request and the files come from a private thread, so only its owner may show them to more people.
        if ($from?->isPrivate() === true && ($validated['visibility'] ?? null) === ThreadVisibility::Team->value) {
            throw new ToolRefused('This thread is private, so a separate thread from it is private too. Leave visibility out. The person can share the new thread from its page.');
        }

        $visibility = ThreadVisibility::tryFrom((string) ($validated['visibility'] ?? '')) ?? ($from?->isPrivate() === true ? ThreadVisibility::Private : $person->default_thread_visibility);

        try {
            $thread = $this->starter->start(
                $person,
                $repository->slug,
                ($validated['mode'] ?? 'change') === 'research' ? TaskMode::Research : TaskMode::Fix,
                $validated['description'],
                $this->accountId($person, $validated['claude_account'] ?? null, $from),
                $validated['model'] ?? null,
                extraRepositories: $validated['repositories'] ?? [],
                sendKey: $sendKey,
                effort: $validated['effort'] ?? null,
                source: $from === null ? ThreadSource::Cli : ThreadSource::Dashboard,
                visibility: $visibility,
                pendingExistingWork: $continues,
                // Claude wrote the request here, so the owner still confirms that a private thread may publish.
                isPublishConfirmed: $from === null && $visibility === ThreadVisibility::Private,
                context: $from === null ? null : [YakTask::STARTED_FROM_THREAD => $from->id, YakTask::STARTED_FROM_OUTSIDE_TEXT => app(OutsideText::class)->started($from)],
                claim: $from === null ? null : function (YakTask $task) use ($caller, $continues, $files): void {
                    $started = Thread::query()->withoutGlobalScopes()->findOrFail($task->thread_id);
                    $started->forceFill(['holds_text_of_another_thread' => true])->save();
                    ThreadTarget::carryFromCaller($caller, $started);

                    // If the start is lost after the commit, yak:reap-lost-pending finds the task by this stamp. The check of a
                    // branch or pull request has its own run instead, but that run starts only after the files are copied.
                    if ($continues === null || $files !== []) {
                        $task->update(['dispatched_at' => now()]);
                    }
                },
                launches: $from === null,
            );
        } catch (ThreadAccountUnavailable $unavailable) {
            throw new ToolRefused($unavailable->getMessage());
        }

        if ($from === null) {
            if ($continues !== null) {
                ResolveExistingWork::start($thread, $continues, $person);
            }

            return $this->started($thread, null);
        }

        app(SeparateThreadCard::class)->publish($from, $thread, $files === [] ? 'started' : 'starting', count($files), names: $files, continues: $continues);

        // The thread driver runs this tool inside a transaction, and a worker cannot find the new thread before it commits.
        DB::afterCommit(fn () => match (true) {
            $files !== [] => StartSeparateThreadJob::dispatch($thread->id, $from->id, $files, $continues?->pullRequest, $continues?->branch),
            $continues !== null => ResolveExistingWork::start($thread, $continues, $person),
            default => $this->starter->launch($thread, $thread->tasks()->firstOrFail()),
        });

        return $this->started($thread, $from);
    }

    private function started(Thread $thread, ?Thread $from): Response
    {
        return Response::text("Started thread {$thread->public_id}: " . route('threads.show', $thread) . ($from === null ? '' : "\nIt works on its own and nothing comes back here. The person sees a card with its link. Do not start it again."));
    }

    /**
     * Claude may only start a separate thread while it works on words that the person wrote: not on a report of a
     * sub-thread, an automation, or the request that another thread wrote.
     *
     * @throws ToolRefused
     */
    private function assertPersonAsked(Thread $from, User $person): void
    {
        $turn = ThreadTurns::activeTurn($from);

        if ($turn === null || ! ThreadTurnMessage::query()->where('task_run_id', $turn->id)->where('author_user_id', $person->id)->whereIn('source', ['thread', ...TurnSpeaker::OUTSIDE_SOURCES])->exists()) {
            throw new ToolRefused('Only a person can ask for a separate thread, and no person wrote the request of this turn. You may suggest one in your reply.');
        }
    }

    /**
     * @throws ToolRefused
     */
    private function assertStaysInPublicRepository(Thread $from, Request $request): void
    {
        if ($from->hasPublicRepoLimits() && (strcasecmp((string) $request->get('repo'), $from->repo) !== 0 || (array) $request->get('repositories') !== [])) {
            throw new ToolRefused("This thread works in a public repo, so it can start a separate thread only in {$from->repo}, without other repositories. The person can start any other thread with New thread.");
        }
    }

    /**
     * The account the person named, by id or name, among their own and the shared ones.
     *
     * @throws ToolRefused
     */
    private function accountId(User $person, ?string $reference, ?Thread $from): ?int
    {
        if ($reference === null || trim($reference) === '') {
            return null;
        }

        $accounts = ClaudeAccount::query()->checked()
            ->where(fn ($query) => $query->whereNull('owner_user_id')->orWhere('owner_user_id', $person->id))
            ->orderBy('name')
            ->get();

        $account = $accounts->first(fn (ClaudeAccount $candidate): bool => (string) $candidate->id === trim($reference) || strcasecmp($candidate->name, trim($reference)) === 0);

        if ($account === null) {
            if ($from !== null) {
                throw new ToolRefused("{$person->name} has no Claude account by that name. Leave claude_account out to use their default.");
            }

            $names = $accounts->map(fn (ClaudeAccount $candidate): string => "{$candidate->name} ({$candidate->id})")->implode(', ');

            throw new ToolRefused("No Claude account by that name. Pick one of: {$names}.");
        }

        return $account->id;
    }
}
