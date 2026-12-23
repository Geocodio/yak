<?php

namespace App\Mcp\Tools;

use App\DataTransferObjects\PendingExistingWork;
use App\Enums\EffortLevel;
use App\Enums\RepositoryRole;
use App\Enums\TaskMode;
use App\Enums\ThreadSource;
use App\Enums\ThreadVisibility;
use App\Mcp\ToolCaller;
use App\Mcp\ToolRefused;
use App\Models\ClaudeAccount;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use App\Services\ClaudeAccounts\ClaudeModelCatalog;
use App\Services\Repositories\RepositoryPeople;
use App\Services\Threads\ExistingWork\ExistingWorkResolver;
use App\Services\Threads\ExistingWork\ResolveExistingWork;
use App\Services\Threads\ThreadAccountUnavailable;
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
     * Inside a thread, spawn_thread starts the helpers.
     */
    public function hiddenIn(Thread $thread): bool
    {
        return true;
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

        $visibility = ThreadVisibility::tryFrom((string) ($validated['visibility'] ?? '')) ?? $person->default_thread_visibility;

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
                isPublishConfirmed: $visibility === ThreadVisibility::Private,
            );
        } catch (ThreadAccountUnavailable $unavailable) {
            throw new ToolRefused($unavailable->getMessage());
        }

        if ($continues !== null) {
            ResolveExistingWork::start($thread, $continues, $person);
        }

        return Response::text("Started thread {$thread->public_id}: " . route('threads.show', $thread));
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
