<?php

namespace App\Services\Automations\Tools;

use App\DataTransferObjects\YakToolResult;
use App\Enums\AutomationTrigger;
use App\Models\Automation;
use App\Models\Connection;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use App\Services\Automations\AutomationProposal;
use App\Services\Automations\AutomationSchedule;
use App\Services\Automations\ConnectionToolKind;
use App\Services\Repositories\RepositoryPeople;
use App\Services\Threads\Repos\RepositoryAccess;
use App\Services\Threads\ThreadPageRevision;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Serves `propose_automation`: a draft card in the thread that a person turns on.
 *
 * Owner: setup
 */
class ProposeAutomationHandler
{
    private const array V2_FIELDS = ['repos', 'steps', 'outcomes', 'write_tools_wanted', 'guardrails', 'memory', 'evidence', 'trigger_reason', 'schedule_reason', 'tell_reason'];

    public function __construct(private readonly ConnectionToolKind $toolKind, private readonly AutomationProposal $proposals) {}

    /**
     * @param  array<string, mixed>  $input
     */
    public function handle(Thread $thread, array $input): YakToolResult
    {
        $name = mb_substr(trim((string) ($input['name'] ?? '')), 0, 120);
        $trigger = AutomationTrigger::tryFrom((string) ($input['trigger'] ?? ''));

        if ($name === '' || trim((string) ($input['what'] ?? '')) === '' || $trigger === null) {
            return new YakToolResult(true, 'propose_automation needs a name, what to do and a trigger of time, call or check.');
        }

        $repository = isset($input['repo']) && is_string($input['repo']) ? $input['repo'] : null;

        $person = User::query()->find($thread->owner_user_id ?? $thread->created_by_user_id);

        if ($repository !== null) {
            $active = Repository::query()->selectable()->where('is_active', true)->when($person, fn (Builder $query, User $found) => app(RepositoryPeople::class)->scopeRepositories($query, $found))->orderBy('slug')->get();
            $openToEveryone = app(RepositoryAccess::class)->openToEveryoneIn($thread, $active)->pluck('slug');

            if (! $openToEveryone->contains($repository)) {
                return new YakToolResult(true, "{$repository} is not an active repository. The active ones are: {$openToEveryone->implode(', ')}.");
            }
        }

        $check = null;

        if ($trigger === AutomationTrigger::Check) {
            $check = $this->check($input['check'] ?? null);

            if (is_string($check)) {
                return new YakToolResult(true, $check);
            }
        }

        $notes = [];
        $proposal = null;

        // The fields of version 2 are checked against what the person who asked for the draft may use.
        if (array_intersect_key($input, array_flip(self::V2_FIELDS)) !== []) {
            $checked = $person === null ? 'Nobody owns this conversation, so there is nobody to propose for.' : $this->proposals->validate($person, $input, thread: $thread);

            if (is_string($checked)) {
                return new YakToolResult(true, $checked);
            }

            ['proposal' => $proposal, 'notes' => $notes] = $checked;
            $repos = $proposal['repos']['value'] ?? null;

            // The card of version 1 reads one repository; the first of the list stands for it until Turn on.
            $repository = $repos === null ? $repository : ($repos['slugs'][0] ?? null);
        }

        $schedule = is_array($input['schedule'] ?? null) ? $input['schedule'] : null;
        $names = array_values(array_filter(array_map(fn (mixed $name): string => trim((string) $name), (array) ($input['tell'] ?? []))));
        $people = $this->people($names);
        $proposed = [
            'name' => $name,
            'prompt' => (string) $input['what'],
            'trigger' => $trigger,
            'schedule' => $trigger === AutomationTrigger::Time ? AutomationSchedule::normalize([
                ...($schedule ?? []),
                'daysOfWeek' => $schedule['days_of_week'] ?? $schedule['day_of_week'] ?? null,
                'dayOfMonth' => $schedule['day_of_month'] ?? null,
            ]) : null,
            // Without a named zone the time is in the local time of whoever turns it on.
            'timezone' => is_string($input['timezone'] ?? null) && in_array($input['timezone'], AutomationSchedule::timezones(), true) ? $input['timezone'] : null,
            'check' => $check,
            'repository' => $repository,
            'tell_user_ids' => $people->modelKeys(),
        ];

        if ($proposal !== null) {
            $proposed['proposal'] = $proposal;
        }

        $proposed['daily_limit'] = AutomationSchedule::dailyLimit($proposed['schedule']);

        // A person may turn the draft on at this moment: under the lock it is either still a draft, or theirs.
        $isChange = DB::transaction(function () use ($thread, $name, $proposed): ?bool {
            $existing = Automation::query()->where('thread_id', $thread->id)->where('name', $name)->latest('id')->lockForUpdate()->first();

            if ($existing !== null && ! $existing->is_draft) {
                return null;
            }

            ($existing ?? new Automation(['thread_id' => $thread->id, 'allowed_writes' => [], 'is_private' => true]))->fill($proposed)->save();

            return $existing !== null;
        });

        if ($isChange === null) {
            return new YakToolResult(true, "A person has turned on \"{$name}\" already, so only a person can change it, on the Automations page. Say what to change there.");
        }

        ThreadPageRevision::bump($thread->id);

        $found = $people->flatMap(fn (User $user): array => [mb_strtolower($user->name), mb_strtolower($user->email)])->all();
        $unknown = array_filter($names, fn (string $name): bool => ! in_array(mb_strtolower($name), $found, true));

        return new YakToolResult(false, "The draft \"{$name}\" " . ($isChange ? 'was changed and is' : 'is') . ' on the card in this conversation. It does nothing until a person turns it on there.'
            . ($notes === [] ? '' : ' ' . implode(' ', $notes))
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
}
