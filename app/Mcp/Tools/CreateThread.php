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
use App\Services\Threads\SeparateThreadCard;
use App\Services\Threads\ThreadAccountUnavailable;
use App\Services\Threads\ThreadStarter;
use App\Services\Threads\ThreadTurns;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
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
            $this->assertPersonNamedRepositories($from, $person, $request);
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
     * A thread in a public repository reads what strangers write, and a thread in another repository can have private
     * access. So the person has to name that repository in this turn: Claude cannot pick it from an issue.
     *
     * @throws ToolRefused
     */
    private function assertPersonNamedRepositories(Thread $from, User $person, Request $request): void
    {
        if (! $from->hasPublicRepoLimits()) {
            return;
        }

        $others = array_filter(
            [$request->get('repo'), ...array_column((array) $request->get('repositories'), 'repo')],
            fn (mixed $slug): bool => is_string($slug) && strcasecmp($slug, $from->repo) !== 0,
        );

        if ($others === []) {
            return;
        }

        $words = self::comparable($this->wordsOfPerson($from, $person));

        foreach ($others as $slug) {
            $name = Str::afterLast($slug, '/');
            // A private copy with the same name as the public repository needs its full name.
            $needed = strcasecmp($name, Str::afterLast($from->repo, '/')) === 0 ? $slug : $name;

            if (! str_contains($words, self::comparable($needed))) {
                throw new ToolRefused("This thread works in a public repo, so a separate thread in another repository starts only when {$person->name} names that repository in this turn, in Yak or Slack. They did not write \"{$needed}\". Ask them which repository they want.");
            }
        }
    }

    /**
     * What the person typed or picked in this turn. The text of an issue, an email or a review can hold the words of
     * others, and the question of an answer is Claude's, so neither counts.
     */
    private function wordsOfPerson(Thread $from, User $person): string
    {
        $turn = ThreadTurns::activeTurn($from);

        $messages = ThreadTurnMessage::query()
            ->where('task_run_id', $turn?->id)
            ->where('author_user_id', $person->id)
            ->whereIn('source', ['thread', 'slack'])
            ->get();
        $words = [];

        foreach ($messages as $message) {
            $answered = $message->answered_questions;

            if ($answered === null) {
                // The first turn of a task stores no text of its own: the request is the description.
                $words[] = $message->text ?? $turn?->task?->description;

                continue;
            }

            $words[] = $answered['note'] ?? null;

            foreach ($answered['questions'] ?? [] as $question) {
                $words[] = $question['other'] ?? null;
                array_push($words, ...array_column(array_filter($question['options'] ?? [], fn (array $option): bool => $option['chosen'] ?? false), 'label'));
            }
        }

        return implode("\n", $words);
    }

    /**
     * Lower case words between single dashes, so "Acme Docs" matches acme-docs, and "documents" does not match docs.
     */
    private static function comparable(string $text): string
    {
        return '-' . trim((string) preg_replace('/[^a-z0-9]+/', '-', mb_strtolower($text)), '-') . '-';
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
