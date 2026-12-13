<?php

namespace App\Services\Automations;

use App\DataTransferObjects\YakToolCall;
use App\DataTransferObjects\YakToolResult;
use App\Enums\AutomationTrigger;
use App\Enums\TurnMessageKind;
use App\Models\Automation;
use App\Models\AutomationRun;
use App\Models\Connection;
use App\Models\PendingSteeringMessage;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Services\Threads\ThreadPageRevision;
use App\Services\Threads\ThreadTurns;
use App\Services\Threads\TurnRequester;
use App\Services\Threads\YakToolRouter;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Serves the automation tools and passes every other tool to the router it wraps. In the thread of an
 * automation run it also refuses a connection tool that writes, unless the card allowed it by name.
 */
class AutomationToolRouter implements YakToolRouter
{
    public function __construct(
        private readonly YakToolRouter $inner,
        private readonly AutomationOutcomes $outcomes,
        private readonly ConnectionToolKind $toolKind,
    ) {}

    public function handle(Thread $thread, YakToolCall $call): YakToolResult
    {
        return match ($call->tool) {
            'propose_automation' => $this->propose($thread, $call->input),
            'finish_run' => $this->finish($thread, $call->input),
            'connection_call' => $this->refuseUnallowedWrite($thread, $call) ?? $this->inner->handle($thread, $call),
            default => $this->inner->handle($thread, $call),
        };
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function propose(Thread $thread, array $input): YakToolResult
    {
        $name = mb_substr(trim((string) ($input['name'] ?? '')), 0, 120);
        $trigger = AutomationTrigger::tryFrom((string) ($input['trigger'] ?? ''));

        if ($name === '' || trim((string) ($input['what'] ?? '')) === '' || $trigger === null) {
            return new YakToolResult(true, 'propose_automation needs a name, what to do and a trigger of time, call or check.');
        }

        $existing = Automation::query()->where('thread_id', $thread->id)->where('name', $name)->latest('id')->first();

        if ($existing !== null && ! $existing->is_draft) {
            return new YakToolResult(true, "A person has turned on \"{$name}\" already, so only a person can change it, on the Automations page. Say what to change there.");
        }

        $repository = isset($input['repo']) && is_string($input['repo']) ? $input['repo'] : null;

        if ($repository !== null && ! Repository::query()->selectable()->where('slug', $repository)->where('is_active', true)->exists()) {
            $active = Repository::query()->where('is_active', true)->selectable()->orderBy('slug')->pluck('slug')->implode(', ');

            return new YakToolResult(true, "{$repository} is not an active repository. The active ones are: {$active}.");
        }

        $check = null;

        if ($trigger === AutomationTrigger::Check) {
            $check = $this->check($input['check'] ?? null);

            if (is_string($check)) {
                return new YakToolResult(true, $check);
            }
        }

        $schedule = is_array($input['schedule'] ?? null) ? $input['schedule'] : null;
        $names = array_values(array_filter(array_map(fn (mixed $name): string => trim((string) $name), (array) ($input['tell'] ?? []))));
        $people = $this->people($names);
        $automation = $existing ?? new Automation(['thread_id' => $thread->id, 'allowed_writes' => []]);
        $automation->fill([
            'name' => $name,
            'prompt' => (string) $input['what'],
            'trigger' => $trigger,
            'schedule' => $trigger === AutomationTrigger::Time ? array_filter([
                'every' => $schedule['every'] ?? 'day',
                'at' => $schedule['at'] ?? '09:00',
                'dayOfWeek' => $schedule['day_of_week'] ?? null,
                'dayOfMonth' => $schedule['day_of_month'] ?? null,
            ]) : null,
            'timezone' => is_string($input['timezone'] ?? null) && in_array($input['timezone'], timezone_identifiers_list(), true) ? $input['timezone'] : config('app.timezone'),
            'check' => $check,
            'repository' => $repository,
            'tell_user_ids' => $people->modelKeys(),
        ])->save();
        ThreadPageRevision::bump($thread->id);

        $found = $people->flatMap(fn (User $user): array => [mb_strtolower($user->name), mb_strtolower($user->email)])->all();
        $unknown = array_filter($names, fn (string $name): bool => ! in_array(mb_strtolower($name), $found, true));

        return new YakToolResult(false, "The draft \"{$name}\" " . ($existing === null ? 'is' : 'was changed and is') . ' on the card in this conversation. It does nothing until a person turns it on there.'
            . ($unknown === [] ? '' : ' Yak knows nobody called ' . implode(', ', $unknown) . ', so they will not be told. Say so, and use the email address when you know it.'));
    }

    /**
     * @return array<string, mixed>|string a sentence for the agent when the check cannot be used
     */
    private function check(mixed $input): array|string
    {
        $input = is_array($input) ? $input : [];
        $connection = Connection::query()->where('slug', (string) ($input['connection'] ?? ''))->where('is_active', true)->first();

        if ($connection === null) {
            return 'A check needs a connection that exists. Name it by its slug.';
        }

        $tool = (string) ($input['tool'] ?? '');

        if (! $this->toolKind->isRead($connection, $tool)) {
            return "{$tool} does not say that it only reads. A check can only call a tool that reads.";
        }

        return [
            'connectionId' => $connection->id,
            'tool' => $tool,
            'arguments' => (array) ($input['arguments'] ?? []),
            'path' => (string) ($input['path'] ?? ''),
            'everyMinutes' => (int) ($input['every_minutes'] ?? 60),
            'rule' => ['kind' => $input['rule']['kind'] ?? 'above', 'value' => $input['rule']['value'] ?? 0, 'window' => 5],
        ];
    }

    /**
     * @param  list<string>  $names  email addresses or names, in any case
     * @return Collection<int, User>
     */
    private function people(array $names): Collection
    {
        $names = array_map(mb_strtolower(...), $names);

        return User::query()->whereIn(DB::raw('lower(email)'), $names)->orWhereIn(DB::raw('lower(name)'), $names)->get();
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function finish(Thread $thread, array $input): YakToolResult
    {
        $run = $thread->isRoot() ? $this->runOf($thread) : null;
        $turn = ThreadTurns::activeTurn($thread);

        // The turn of a person in the thread never ends a run that still waits behind it.
        if ($run === null || ($turn !== null && ! $run->hasBegunBy($turn))) {
            return new YakToolResult(true, 'This thread is not a run of an automation, so there is nothing to finish.');
        }

        $outcome = ($input['outcome'] ?? null) === 'result' ? 'result' : 'nothing';
        $this->outcomes->finish($run, $thread, $outcome, isset($input['headline']) ? (string) $input['headline'] : null);

        return new YakToolResult(false, 'The run is recorded. End your turn now.');
    }

    private function runOf(Thread $root): ?AutomationRun
    {
        return $root->automation_run_id === null ? null : AutomationRun::query()->with('automation')->find($root->automation_run_id);
    }

    private function refuseUnallowedWrite(Thread $thread, YakToolCall $call): ?YakToolResult
    {
        $run = $this->runOf($thread->rootThread());

        if ($run === null || $this->isAskedByAPersonAfter($run, $thread)) {
            return null;
        }

        $tool = (string) ($call->input['tool'] ?? '');
        $connection = Connection::query()->where('slug', (string) ($call->input['connection'] ?? ''))->first();

        if ($connection === null || $this->toolKind->isRead($connection, $tool) || in_array(ConnectionToolKind::writeName($connection, $tool), $run->automation->allowed_writes, true)) {
            return null;
        }

        return new YakToolResult(true, "{$tool} changes something in {$connection->name}. This automation was not allowed to do that.");
    }

    /**
     * Whether the turn is a request that a person wrote in the thread after the automation's work had ended. The run's
     * own turn, also while it waits behind others, a late report of a sub-thread and the sub-threads themselves keep the
     * limits of the automation.
     */
    private function isAskedByAPersonAfter(AutomationRun $run, Thread $thread): bool
    {
        $turn = ThreadTurns::activeTurn($thread);

        if ($thread->isChild() || $turn === null) {
            return false;
        }

        // A run that still waits for its turn has done nothing yet: the one before it is the work that ended.
        $lastRun = $run->hasBegunBy($turn) ? $run : AutomationRun::query()->where('thread_id', $thread->id)->where('id', '<', $run->id)->latest('id')->first();

        if ($lastRun?->finished_at === null || $turn->started_at->lt($lastRun->finished_at)) {
            return false;
        }

        $request = TurnRequester::requestMessage($turn);

        // The first turn of the automation, and a new try of it, stores no text of its own.
        return $request?->author_user_id !== null
            && $request->source !== PendingSteeringMessage::AUTOMATION_SOURCE
            && ThreadTurnMessage::query()->where('task_run_id', $turn->id)->where('kind', TurnMessageKind::Prompt)->oldest('id')->value('text') !== null;
    }
}
