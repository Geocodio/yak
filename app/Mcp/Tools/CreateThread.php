<?php

namespace App\Mcp\Tools;

use App\DataTransferObjects\PendingExistingWork;
use App\Enums\EffortLevel;
use App\Enums\RepositoryRole;
use App\Enums\TaskMode;
use App\Enums\ThreadSource;
use App\Enums\ThreadVisibility;
use App\Exceptions\ThreadActionRefused;
use App\Mcp\ToolCaller;
use App\Mcp\ToolRefused;
use App\Models\ClaudeAccount;
use App\Models\PendingSteeringMessage;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Services\ClaudeAccounts\ClaudeModelCatalog;
use App\Services\Connections\ConnectionSensitivity;
use App\Services\Repositories\RepositoryPeople;
use App\Services\Threads\ExistingWork\ExistingWorkResolver;
use App\Services\Threads\ExistingWork\ResolveExistingWork;
use App\Services\Threads\PublicRepos\RepositoryMix;
use App\Services\Threads\ThreadAccountUnavailable;
use App\Services\Threads\ThreadRequesters;
use App\Services\Threads\ThreadStarter;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('create_thread')]
#[Description('Start a new Yak thread in your name, with the options of the new-thread form. Write `description` as the full request: the thread sees nothing else of this conversation. `mode` change edits code and opens a pull request; research only reads and answers. `repo` is the main repository as owner/name; `repositories` adds more, each with role changes or context. `visibility` team or private; without it, your default. `claude_account` is the name or id of one of your accounts or a shared one; leave out `claude_account`, `model` and `effort` to use your defaults. `branch` or `pull_request` continues existing work in `repo`. An unknown repo or account answers with the ones you may pick. Answers with the id and link of the new thread.')]
class CreateThread extends YakTool
{
    public function __construct(
        private readonly ThreadStarter $starter,
        private readonly ExistingWorkResolver $existingWork,
    ) {}

    /**
     * Inside a thread, spawn_thread starts the helpers. Only an idea starts its build as a thread of its own.
     */
    public function hiddenIn(Thread $thread): bool
    {
        return ! $thread->is_idea;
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
        ];
    }

    protected function run(Request $request, ToolCaller $caller): Response
    {
        $person = $caller->requirePerson();
        $repository = Repository::findBySlugOrAlias((string) $request->get('repo'));

        $people = app(RepositoryPeople::class);

        // A repository that the person cannot open on GitHub answers like one that does not exist.
        if ($repository?->is_active !== true || ! $people->canSee($person, $repository)) {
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

        $pullRequest = isset($validated['pull_request']) ? (int) $validated['pull_request'] : null;
        $branch = $validated['branch'] ?? null;
        $this->existingWork->precheck($repository->slug, $pullRequest, $branch);
        $continues = $pullRequest === null && $branch === null ? null : new PendingExistingWork($pullRequest, $branch);

        $idea = $caller->thread;
        $visibility = ThreadVisibility::tryFrom((string) ($validated['visibility'] ?? '')) ?? ($idea?->isPrivate() === true ? ThreadVisibility::Private : $person->default_thread_visibility);

        if ($idea !== null) {
            $roles = array_column($validated['repositories'] ?? [], 'role', 'repo');
            $changed = [$repository->slug, ...array_keys($roles, RepositoryRole::Changes->value, true)];
            $this->assertMayLeave($idea, $visibility, $changed, array_keys($roles, RepositoryRole::Context->value, true));
        }

        try {
            $thread = $this->starter->start(
                $person,
                $repository->slug,
                ($validated['mode'] ?? 'change') === 'research' ? TaskMode::Research : TaskMode::Fix,
                $validated['description'],
                $this->accountId($person, $validated['claude_account'] ?? null),
                $validated['model'] ?? null,
                extraRepositories: $validated['repositories'] ?? [],
                effort: $validated['effort'] ?? null,
                source: ThreadSource::Cli,
                visibility: $visibility,
                pendingExistingWork: $continues,
                // A person confirms the publish of a private thread that an agent started, on that thread.
                isPublishConfirmed: $visibility === ThreadVisibility::Private && $idea === null,
                // Claude wrote the request, so the new thread never takes its words for an approval of the person.
                taskSource: $idea === null ? null : PendingSteeringMessage::AGENT_SOURCE,
                claim: $idea === null ? null : function (YakTask $task) use ($idea): void {
                    $build = Thread::query()->withoutGlobalScopes()->findOrFail($task->thread_id);
                    $build->update(['asked_by_user_ids' => $this->requestersOf($idea)]);
                    app(RepositoryPeople::class)->rememberReads($build, $idea);
                },
            );
        } catch (ThreadAccountUnavailable $unavailable) {
            throw new ToolRefused($unavailable->getMessage());
        }

        if ($idea !== null) {
            app(ConnectionSensitivity::class)->copyUses($idea, $thread);
        }

        if ($continues !== null) {
            ResolveExistingWork::start($thread, $continues, $person);
        }

        return Response::text("Started thread {$thread->public_id}: " . route('threads.show', $thread));
    }

    /**
     * The people who shaped the idea, whom the co-owner check of the build judges too: their words are in its request.
     * Somebody without a Yak account stands as an id that no user has, so the check counts a person without access.
     *
     * @return list<int>|null
     */
    private function requestersOf(Thread $idea): ?array
    {
        return ThreadRequesters::withPeople(null, ...app(ThreadRequesters::class)->everyoneWhoAskedIn($idea)->map(fn (array $requester): int => $requester['user']->id ?? -1)->all());
    }

    /**
     * What an idea knows may hold private text, so it goes to no public repository without a person, and to the team only
     * when whoever sees the build or its pull request may use every sensitive connection and open every repository that
     * the idea read. Everybody who can write in a private idea may start a build for the team, not only its owner:
     * whoever shares an idea trusts these people with what it decided.
     *
     * @param  list<string>  $changed  the repositories that get a pull request
     * @param  list<string>  $context
     *
     * @throws ToolRefused
     * @throws ThreadActionRefused
     */
    private function assertMayLeave(Thread $idea, ThreadVisibility $visibility, array $changed, array $context): void
    {
        $public = app(RepositoryMix::class)->publicOf([...$changed, ...$context]);

        if ($public !== []) {
            throw new ToolRefused("{$public[0]} is public, so a person starts that thread. Save the full request as a shared file, and ask the person to read it and start it with New thread.");
        }

        if ($visibility === ThreadVisibility::Team) {
            app(ConnectionSensitivity::class)->assertMayShare($idea->rootThread(), null);
            $people = app(RepositoryPeople::class);
            $closed = $people->closedToReadersOf($changed, $context, $people->repositoriesOfFamily($idea));

            if ($closed !== []) {
                throw new ToolRefused('Not everybody who would see this build or its pull request can open ' . implode(', ', $closed) . ' on GitHub, which this idea read. Start it with visibility private, or say so to the person.');
            }
        }
    }

    /**
     * The account the person named, by id or name, among their own and the shared ones.
     *
     * @throws ToolRefused
     */
    private function accountId(User $person, ?string $reference): ?int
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
            $names = $accounts->map(fn (ClaudeAccount $candidate): string => "{$candidate->name} ({$candidate->id})")->implode(', ');

            throw new ToolRefused("No Claude account by that name. Pick one of: {$names}.");
        }

        return $account->id;
    }
}
