<?php

namespace App\Services\Automations;

use App\Enums\AutomationRunReason;
use App\Enums\AutomationRunState;
use App\Models\Automation;
use App\Models\AutomationRun;
use App\Models\Connection;
use App\Models\User;
use App\Services\Connections\ConnectionAccess;
use App\Services\Connections\ConnectionCaller;
use App\Services\Connections\ConnectionCheckReader;

/**
 * Reads one number from a connection tool and wakes Yak when it breaks the rule, once for each incident:
 * the check stays quiet until the number was normal again. What it remembers belongs to the check as it is now: a
 * changed check starts with no earlier readings and no open incident.
 */
class AutomationCheck
{
    private const READINGS_KEPT = 50;

    public function __construct(
        private readonly ConnectionCaller $caller,
        private readonly ConnectionCheckReader $reader,
        private readonly ConnectionAccess $access,
        private readonly AutomationRunner $runner,
        private readonly AutomationOutcomes $outcomes,
        private readonly AutomationNotice $notice,
    ) {}

    public function run(Automation $automation): AutomationRun
    {
        $check = $automation->check ?? [];
        $creator = User::query()->find($automation->created_by_user_id);
        $connection = Connection::query()->whereKey($check['connectionId'] ?? 0)->first();

        if ($creator === null || $connection === null || ! $this->access->mayUse($creator, $connection)) {
            $reason = $connection === null ? 'The connection of the check is gone.' : "{$connection->name} is not available to the person who turned this on any more.";

            return $this->outcomes->pauseWithoutRun($automation, $this->record($automation, AutomationRunState::Running), $reason);
        }

        $answer = $this->caller->call($connection, $creator, (string) $check['tool'], (array) ($check['arguments'] ?? []));

        if ($answer->isError) {
            return $this->outcomes->failed($this->record($automation, AutomationRunState::Running), "{$connection->name} did not answer.");
        }

        $reading = $this->reader->number($answer->text, (string) $check['path']);
        $state = ($automation->check_state['key'] ?? null) === $automation->checkKey() ? ($automation->check_state ?? []) : [];

        if ($reading === null) {
            if (! ($state['unreadableNotified'] ?? false)) {
                $this->notice->tellCreator($automation, 'Could not read a number from the check.');
            }

            $automation->forceFill(['check_state' => [...$state, 'key' => $automation->checkKey(), 'unreadableNotified' => true]])->save();

            return $this->record($automation, AutomationRunState::Quiet, 'Could not read a number');
        }

        $readings = array_map('floatval', array_values((array) ($state['readings'] ?? [])));
        $matches = $this->matches($check['rule'], $reading, $readings);
        $wasInIncident = (bool) ($state['inIncident'] ?? false);
        $automation->forceFill(['check_state' => [
            'key' => $automation->checkKey(),
            'readings' => array_slice([...$readings, $reading], -self::READINGS_KEPT),
            'inIncident' => $matches,
            'unreadableNotified' => false,
        ]])->save();

        if ($matches && ! $wasInIncident) {
            // One run for each repository, so a public repository is refused on its own and the others still run.
            $runs = $this->runner->startFor($automation, AutomationRunReason::Check, repository: null, incidentKey: 'check', reading: $reading, checkText: $this->describe($check['rule'], $reading));

            // A skipped start told nobody, so the next reading above the rule is still the news.
            if (collect($runs)->every(fn (AutomationRun $run): bool => $run->state === AutomationRunState::Skipped)) {
                $automation->forceFill(['check_state' => [...$automation->check_state ?? [], 'inIncident' => false]])->save();
            }

            return $runs[0];
        }

        return $this->record($automation, AutomationRunState::Quiet, null, $reading);
    }

    /**
     * @param  array{kind: string, value: float|int, window?: int}  $rule
     * @param  list<float|int>  $readings  the earlier readings, oldest first
     */
    private function matches(array $rule, float $reading, array $readings): bool
    {
        return match ($rule['kind']) {
            'above' => $reading > $rule['value'],
            'below' => $reading < $rule['value'],
            default => $this->differsFromAverage($rule, $reading, $readings),
        };
    }

    /**
     * @param  array{value: float|int, window?: int}  $rule
     * @param  list<float|int>  $readings
     */
    private function differsFromAverage(array $rule, float $reading, array $readings): bool
    {
        $recent = array_slice($readings, -max(1, (int) ($rule['window'] ?? 5)));

        if ($recent === []) {
            return false;
        }

        $average = array_sum($recent) / count($recent);

        return $average === 0.0 ? $reading !== 0.0 : abs($reading - $average) / abs($average) * 100 > $rule['value'];
    }

    /**
     * @param  array{kind: string, value: float|int}  $rule
     */
    private function describe(array $rule, float $reading): string
    {
        $limit = match ($rule['kind']) {
            'above' => "above {$rule['value']}",
            'below' => "below {$rule['value']}",
            default => "more than {$rule['value']} percent away from its recent average",
        };

        return "The number the check reads is {$reading}, which is {$limit}.";
    }

    private function record(Automation $automation, AutomationRunState $state, ?string $headline = null, ?float $reading = null): AutomationRun
    {
        return $automation->runs()->create([
            'reason' => AutomationRunReason::Check,
            'state' => $state,
            'headline' => $headline,
            ...$automation->readingColumns($reading),
            'started_at' => now(),
            'finished_at' => $state === AutomationRunState::Running ? null : now(),
        ]);
    }
}
