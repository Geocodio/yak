<?php

namespace App\Services\Plans;

use App\Enums\EffortLevel;
use App\Enums\ThreadKind;
use App\Enums\ThreadTitleSource;
use App\Exceptions\StackRuleViolation;
use App\Exceptions\ThreadActionRefused;
use App\Jobs\Threads\GenerateThreadTitleJob;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadPlan;
use App\Models\ThreadPlanPart;
use App\Models\User;
use App\Services\ClaudeAccounts\ClaudeModelCatalog;
use App\Services\Devices\ShortLockWait;
use App\Services\Stacks\ChildSpawner;
use App\Services\Stacks\PublicTextChecks;
use App\Services\Stacks\StackProgress;
use App\Services\Stacks\StackRules;
use App\Services\Threads\Repos\RepositoryAccess;
use App\Services\Threads\ThreadActions;
use App\Services\Threads\ThreadCloser;
use App\Services\Threads\ThreadPageRevision;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Ramsey\Uuid\Uuid;
use Throwable;

/**
 * The plan of a main thread: one part for each pull request, in merge order. A plan that does not wait for approval
 * starts every part at once; each part becomes a sub-thread with its own sandbox, branch and pull request.
 */
class ThreadPlans
{
    public const int MAX_PARTS = 12;

    public function __construct(
        private readonly StackRules $rules,
        private readonly ChildSpawner $spawner,
        private readonly ThreadActions $actions,
        private readonly PublicTextChecks $checks,
    ) {}

    /**
     * Checks the plan, stores it and starts it unless it waits for approval. The call replaces every part that has not
     * started: parts it does not name are left out. A part that has started stays as it is.
     *
     * @param  array<string, mixed>  $input
     *
     * @throws StackRuleViolation with the one sentence that tells Claude what to change; nothing is stored or started
     */
    public function propose(Thread $thread, ?TaskRun $run, array $input, ?User $requester = null): ThreadPlan
    {
        $this->rules->assertMaySpawn($thread);
        $started = $this->startedParts(ThreadPlan::query()->where('thread_id', $thread->id)->first());
        $parts = $this->validatedParts($thread, $input['parts'] ?? null, $started);
        $limit = min(self::MAX_PARTS, (int) config('yak.threads.max_children'));

        if ($started->pluck('key')->merge(array_column($parts, 'key'))->unique()->count() > $limit) {
            throw new StackRuleViolation("A plan has at most {$limit} parts.");
        }

        /** @var list<int> $abandoned sub-threads whose waiting brief was closed; they close after the transaction */
        $abandoned = [];
        $namesThread = false;

        $plan = ShortLockWait::threadTransaction(function () use ($thread, $input, $parts, $requester, &$abandoned, &$namesThread): ThreadPlan {
            $locked = Thread::query()->withoutGlobalScopes()->lockForUpdate()->findOrFail($thread->id);
            $plan = ThreadPlan::query()->where('thread_id', $locked->id)->lockForUpdate()->first() ?? new ThreadPlan(['thread_id' => $locked->id]);
            $wasStarted = $plan->exists && $plan->isStarted();
            // A plan that grows, or one for side work of a thread with its own pull request, is not what the thread is about.
            $namesThread = ! $wasStarted && ! $locked->repositories()->whereNotNull('pull_request_number')->exists();

            $plan->forceFill([
                'headline' => Str::limit(trim((string) ($input['headline'] ?? '')), 160, ''),
                'waits_for_approval' => ! $wasStarted && (bool) ($input['wait_for_approval'] ?? $plan->waits_for_approval ?? false),
                'needs_joint_test' => (bool) ($input['needs_joint_test'] ?? $plan->needs_joint_test ?? false),
                'requested_by_user_id' => $plan->requested_by_user_id ?? $requester?->id,
            ])->save();

            $stored = $plan->parts()->lockForUpdate()->get()->keyBy('key');
            $hasNewWork = false;

            foreach ($parts as $part) {
                $row = $stored->get($part['key']);

                if ($row?->child_thread_id !== null) {
                    // Under the lock of its sub-thread, so a person cannot send the brief while the part is written.
                    if (! $this->checks->lockWaitingBrief($row->child_thread_id)) {
                        continue;
                    }

                    // The person approves the text for one repo, so a part in another repo gets a sub-thread of its own.
                    if ($row->repo !== $part['repo']) {
                        $this->checks->abandonWaitingBrief($row->child_thread_id);
                        $abandoned[] = $row->child_thread_id;
                        $row->forceFill(['child_thread_id' => null]);
                    }
                }

                $row ??= new ThreadPlanPart(['thread_plan_id' => $plan->id, 'key' => $part['key'], 'position' => 0]);
                $row->forceFill([...Arr::except($part, ['key']), 'left_out_at' => null, 'start_error' => null]);

                // The model, the order and the reason are not the text: they leave the part with the person who wrote it.
                if (! $row->exists || $row->isDirty(['name', 'title', 'repo', 'brief'])) {
                    $row->writtenBy($requester?->id);
                }

                $hasNewWork = $hasNewWork || ! $row->exists || $row->isDirty();
                $row->save();
                $stored->put($part['key'], $row);
            }

            $omitted = $plan->parts()->whereNull('left_out_at')->whereNotIn('key', array_column($parts, 'key'));
            (clone $omitted)->whereNull('child_thread_id')->update(['left_out_at' => now(), 'start_error' => null]);

            // A part whose brief still waits is left out like any part that has not started. A part that started stays.
            foreach ((clone $omitted)->whereNotNull('child_thread_id')->get() as $omittedPart) {
                $omittedChildId = $omittedPart->child_thread_id;

                if ($omittedChildId !== null && $this->checks->abandonWaitingBrief($omittedChildId)) {
                    $abandoned[] = $omittedChildId;
                    $omittedPart->forceFill(['left_out_at' => now(), 'start_error' => null, 'child_thread_id' => null])->save();
                }
            }

            $this->renumber($plan);

            // A test of all parts that ended did not test this work, so it is due again when every part is ready.
            if ($wasStarted && $hasNewWork) {
                $plan->forceFill(['joint_test_state' => null, 'joint_test_summary' => null, 'joint_test_tries' => 0])->save();
                $plan->parts()->update(['sent_back_at' => null]);
            }

            return $plan;
        });

        foreach ($abandoned as $childId) {
            $abandonedChild = Thread::query()->withoutGlobalScopes()->find($childId);
            $abandonedChild === null || app(ThreadCloser::class)->close($abandonedChild, 'left_out');
        }

        ThreadPageRevision::bump($thread->id);

        if ($namesThread) {
            GenerateThreadTitleJob::dispatch($thread->id, GenerateThreadTitleJob::REASON_PLAN);
        }

        if ($plan->isStarted()) {
            $this->startParts($plan, $run);
        } elseif (! $plan->waits_for_approval) {
            $this->start($plan, null, $run);
        }

        return $plan->refresh();
    }

    /**
     * Starts the plan once, each part for the person who wrote it. `$actor` is the person who pressed Start, or null when the
     * plan starts by itself. Two people pressing Start at the same moment start it once: the other press finds it started.
     */
    public function start(ThreadPlan $plan, ?User $actor, ?TaskRun $run = null): bool
    {
        $claimed = ThreadPlan::query()->whereKey($plan->id)->whereNull('started_at')->update(['started_at' => now(), 'started_by_user_id' => $actor?->id]);

        if ($claimed === 0) {
            return false;
        }

        $plan->refresh();
        $this->actions->record($plan->thread, 'plan.started', $actor);
        $this->startParts($plan, $run);

        return true;
    }

    /**
     * Gives every part that has no sub-thread yet one; a part that cannot start keeps the reason and the others go on.
     */
    public function startParts(ThreadPlan $plan, ?TaskRun $run = null): void
    {
        foreach ($plan->parts()->whereNull('left_out_at')->get() as $part) {
            if ($part->child_thread_id === null || $this->checks->briefIsWaiting($part->child_thread_id)) {
                $this->startPart($plan, $part, $run);
            }
        }

        ThreadPageRevision::bump($plan->thread_id);
    }

    /**
     * @param  array{model?: ?string, effort?: ?string, brief?: ?string}  $changes
     *
     * @throws ThreadActionRefused when the part has started already
     */
    public function updatePart(ThreadPlan $plan, string $key, array $changes, ?User $actor): ThreadPlanPart
    {
        $part = $this->lockedUnstartedPart($plan, $key, function (ThreadPlanPart $part) use ($changes, $actor): void {
            $values = [];

            if (isset($changes['model']) && $changes['model'] !== '') {
                if (! in_array($changes['model'], app(ClaudeModelCatalog::class)->acceptedValues(), true)) {
                    throw ThreadActionRefused::because('unknown_model', 'Choose one of the listed models.');
                }

                $values['model'] = $changes['model'];
            }

            if (isset($changes['effort']) && $changes['effort'] !== '') {
                $values['effort'] = EffortLevel::tryFrom($changes['effort'])->value ?? throw ThreadActionRefused::because('unknown_effort', 'Choose one of the listed effort levels.');
            }

            if (isset($changes['brief']) && ! in_array(trim($changes['brief']), ['', trim($part->brief)], true)) {
                $values['brief'] = trim($changes['brief']);
                $part->writtenBy($actor?->id);
            }

            $part->forceFill($values)->save();
        });

        $this->actions->record($plan->thread, 'plan.part_changed', $actor, ['text' => $part->name]);
        ThreadPageRevision::bump($plan->thread_id);

        return $part;
    }

    /**
     * @throws ThreadActionRefused when the part has started already
     */
    public function leaveOut(ThreadPlan $plan, string $key, ?User $actor): void
    {
        $part = $this->lockedUnstartedPart($plan, $key, function (ThreadPlanPart $part): void {
            $part->forceFill(['left_out_at' => now(), 'start_error' => null])->save();
        });

        $this->renumber($plan);
        $this->actions->record($plan->thread, 'plan.part_left_out', $actor, ['text' => $part->name]);
        app(StackProgress::class)->check($plan->thread_id);
        ThreadPageRevision::bump($plan->thread_id);
    }

    /**
     * Tries again to start a part that could not start. A part that has a sub-thread is left alone.
     */
    public function retryPart(ThreadPlan $plan, string $key, ?User $actor): void
    {
        $part = $plan->parts()->where('key', $key)->firstOrFail();

        if ($part->child_thread_id === null && $part->left_out_at === null && $plan->isStarted()) {
            $this->startPart($plan, $part);
            $this->actions->record($plan->thread, 'plan.part_retried', $actor, ['text' => $part->name]);
        }

        ThreadPageRevision::bump($plan->thread_id);
    }

    /**
     * The parts that have a sub-thread whose text is final. A part whose brief waits for a person can still change.
     *
     * @return Collection<int, ThreadPlanPart>
     */
    private function startedParts(?ThreadPlan $plan): Collection
    {
        return ($plan?->parts()->whereNotNull('child_thread_id')->get() ?? collect())
            ->reject(fn (ThreadPlanPart $part): bool => $this->checks->briefIsWaiting($part->child_thread_id))
            ->values();
    }

    private function startPart(ThreadPlan $plan, ThreadPlanPart $part, ?TaskRun $run = null): void
    {
        $root = $plan->thread;
        $requester = $part->requested_by_user_id === null ? null : User::query()->find($part->requested_by_user_id);
        $spawnKey = Uuid::uuid5(Uuid::NAMESPACE_URL, "yak-plan-{$plan->id}-{$part->key}")->toString();
        $findChild = fn (string $key): ?Thread => Thread::query()->withoutGlobalScopes()->where('parent_thread_id', $root->id)->where('spawn_key', $key)->first();

        try {
            $child = $findChild($spawnKey);

            // An earlier sub-thread of this part that is closed or works in another repo is not this part's any more.
            while ($child !== null && ($child->repo !== $part->repo || ! $child->isOpen())) {
                $spawnKey = Uuid::uuid5(Uuid::NAMESPACE_URL, "yak-plan-{$plan->id}-{$part->key}-after-{$child->id}")->toString();
                $child = $findChild($spawnKey);
            }

            $child ??= $this->spawner->spawn($root, $part->name, $part->brief, ThreadKind::Implement, $part->model, $run, $part->repo, $requester, $spawnKey, $part->effort, $part->title, opensPullRequest: true);

            DB::transaction(function () use ($root, $child, $part, $requester): void {
                // The sub-thread is locked, then its brief. A text that a person sent in the meantime stays as it is.
                $isWaiting = $this->checks->lockWaitingBrief($child->id);
                $isChecked = $this->checks->isNeeded($root, $child);

                if (! $isChecked || $isWaiting) {
                    // A part that no person wrote works for nobody: it never gets the person of the turn or the owner instead.
                    $child->tasks()->update(['started_by_user_id' => $requester?->id, 'description' => $part->brief]);
                    $child->forceFill(['brief' => $part->brief, 'asked_by_user_ids' => $part->asked_by_user_ids, 'title' => $part->title, 'title_source' => ThreadTitleSource::Typed, 'opens_pull_request' => true])->save();
                    $child->primaryRepository()->update(['merge_position' => $part->position, 'merge_reason' => $part->why]);
                    $this->checks->refreshBrief($root, $child, $part->title, $part->brief);
                }

                $part->forceFill(['child_thread_id' => $child->id, 'start_error' => null])->save();
            });
            $this->spawner->requestStart($child);
        } catch (StackRuleViolation $violation) {
            $part->forceFill(['start_error' => Str::limit($violation->personMessage ?? $violation->getMessage(), 250, '')])->save();
        } catch (Throwable $exception) {
            report($exception);
            $part->forceFill(['start_error' => 'Yak could not start this part. Try again.'])->save();
        }
    }

    /**
     * @param  callable(ThreadPlanPart): void  $change
     */
    private function lockedUnstartedPart(ThreadPlan $plan, string $key, callable $change): ThreadPlanPart
    {
        return DB::transaction(function () use ($plan, $key, $change): ThreadPlanPart {
            $part = ThreadPlanPart::query()->where('thread_plan_id', $plan->id)->where('key', $key)->lockForUpdate()->firstOrFail();

            if ($part->child_thread_id !== null) {
                throw ThreadActionRefused::because('part_started', 'This part has started already.');
            }

            $change($part);

            return $part;
        });
    }

    /**
     * Positions follow the merge order: a part comes after every part it waits for, and ties keep the order they were written in.
     */
    private function renumber(ThreadPlan $plan): void
    {
        $parts = $plan->parts()->whereNull('left_out_at')->orderBy('id')->get();
        $ordered = self::mergeOrder(array_values($parts->map(fn (ThreadPlanPart $part): array => ['key' => $part->key, 'merge_after' => $part->merge_after])->all()));
        $position = 0;

        foreach ($ordered as $key) {
            $part = $parts->firstWhere('key', $key);

            if ($part === null) {
                continue;
            }

            $part->forceFill(['position' => ++$position])->save();
            $part->childThread?->primaryRepository()->update(['merge_position' => $position]);
        }

        ThreadPlanPart::query()->where('thread_plan_id', $plan->id)->whereNotNull('left_out_at')->update(['position' => 0]);
    }

    /**
     * @param  list<array{key: string, merge_after: list<string>}>  $parts
     * @return list<string> keys in merge order
     *
     * @throws StackRuleViolation when the parts wait for each other in a circle
     */
    public static function mergeOrder(array $parts): array
    {
        $waitsFor = [];

        foreach ($parts as $part) {
            $waitsFor[$part['key']] = array_values(array_intersect($part['merge_after'], array_column($parts, 'key')));
        }

        $ordered = [];

        while ($waitsFor !== []) {
            $ready = array_keys(array_filter($waitsFor, fn (array $keys): bool => array_diff($keys, $ordered) === []));

            if ($ready === []) {
                throw new StackRuleViolation('The parts wait for each other in a circle: ' . implode(', ', array_keys($waitsFor)) . '. Change merge_after so that the order has a first part.');
            }

            $next = $ready[0];
            $ordered[] = $next;
            unset($waitsFor[$next]);
        }

        return $ordered;
    }

    /**
     * @param  Collection<int, ThreadPlanPart>  $started  the parts of the stored plan that have a sub-thread; new parts may merge after them
     * @return list<array{key: string, name: string, title: string, repo: string, brief: string, model: string, effort: ?string, merge_after: list<string>, why: ?string}>
     *
     * @throws StackRuleViolation
     */
    private function validatedParts(Thread $thread, mixed $parts, Collection $started): array
    {
        if (! is_array($parts) || ! array_is_list($parts) || $parts === [] || count($parts) > self::MAX_PARTS) {
            throw new StackRuleViolation('A plan needs between 1 and ' . self::MAX_PARTS . ' parts.');
        }

        $access = app(RepositoryAccess::class);
        $active = $access->openToEveryoneIn($thread, Repository::query()->where('is_active', true)->selectable()->orderBy('slug')->get())->pluck('slug')->all();
        $models = app(ClaudeModelCatalog::class)->acceptedValues();
        $keys = [];
        $clean = [];

        foreach ($parts as $part) {
            if (! is_array($part)) {
                throw new StackRuleViolation('Every part needs a key, a name, a title, a repo and a brief.');
            }

            $key = trim((string) ($part['key'] ?? ''));
            $name = trim((string) ($part['name'] ?? ''));
            $title = trim((string) ($part['title'] ?? ''));
            $brief = trim((string) ($part['brief'] ?? ''));
            $repo = trim((string) ($part['repo'] ?? ''));

            if ($key === '' || $name === '' || $title === '' || $brief === '' || $repo === '') {
                throw new StackRuleViolation('Every part needs a key, a name, a title, a repo and a brief.');
            }

            if (in_array($key, $keys, true)) {
                throw new StackRuleViolation("The key \"{$key}\" is used twice. Give every part its own key.");
            }

            $slug = Repository::query()->where('is_active', true)->where(fn ($query) => $query->where('slug', $repo)->orWhere('github_full_name', $repo))->value('slug');

            // A repository that somebody here cannot open on GitHub answers the same whether or not Yak knows it.
            $refusal = $access->refusalForThread($thread, is_string($slug) ? $slug : $repo);

            if ($refusal !== null) {
                throw new StackRuleViolation($refusal);
            }

            if (! is_string($slug)) {
                throw new StackRuleViolation("The repository \"{$repo}\" is not one of the active repositories. Use one of: " . implode(', ', $active) . '.');
            }

            $model = isset($part['model']) && is_string($part['model']) && $part['model'] !== '' ? $part['model'] : (string) config('yak.sandbox.default_child_model');

            if (! in_array($model, $models, true)) {
                throw new StackRuleViolation('Unknown model. Use one of: ' . implode(', ', ClaudeModelCatalog::FAMILIES) . ', or an exact model id.');
            }

            $keys[] = $key;
            $clean[] = [
                'key' => Str::limit($key, 64, ''),
                'name' => Str::limit($name, 80, ''),
                'title' => Str::limit($title, 160, ''),
                'repo' => $slug,
                'brief' => $brief,
                'model' => $model,
                'effort' => isset($part['effort']) && is_string($part['effort']) ? EffortLevel::tryFrom($part['effort'])?->value : null,
                'merge_after' => array_values(array_map('strval', (array) ($part['merge_after'] ?? []))),
                'why' => isset($part['why']) && is_string($part['why']) && trim($part['why']) !== '' ? Str::limit(trim($part['why']), 250, '') : null,
            ];
        }

        foreach ($clean as $part) {
            $unknown = array_diff($part['merge_after'], $keys, $started->pluck('key')->all());

            if ($unknown !== []) {
                throw new StackRuleViolation("merge_after of \"{$part['key']}\" names " . implode(', ', $unknown) . ', which is not a key of this plan.');
            }
        }

        self::mergeOrder([
            ...$started->map(fn (ThreadPlanPart $part): array => ['key' => $part->key, 'merge_after' => $part->merge_after])->values()->all(),
            ...array_map(fn (array $part): array => ['key' => $part['key'], 'merge_after' => $part['merge_after']], array_values(array_filter($clean, fn (array $part): bool => ! $started->contains('key', $part['key'])))),
        ]);

        return $clean;
    }
}
