<?php

namespace App\Services\Automations;

use App\Enums\AutomationTrigger;
use App\Models\Automation;
use App\Models\ClaudeAccount;
use App\Models\Connection;
use App\Models\User;
use App\Services\Connections\ConnectionAccess;
use App\Services\Threads\ThreadPageRevision;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Turns an automation on or off. Turning on is what a person decides: the automation then runs as that
 * person, on an account of theirs or a shared one, with the writes that the card allowed.
 */
class AutomationSwitch
{
    public function __construct(
        private readonly AutomationSchedule $schedule,
        private readonly ConnectionAccess $access,
        private readonly ConnectionToolKind $toolKind,
    ) {}

    /**
     * @return string|null the secret address token of a call automation; it is shown once, only its hash is kept
     *
     * @throws ValidationException when the automation is not ready to run
     */
    public function turnOn(Automation $automation, User $actor): ?string
    {
        $this->assertReady($automation, $actor);

        $token = null;
        $attributes = ['created_by_user_id' => $actor->id, 'is_draft' => false, 'is_active' => true, 'paused_reason' => null, 'next_run_at' => null];

        if ($automation->trigger === AutomationTrigger::Call) {
            $token = Str::random(40);
            $attributes['call_token_hash'] = hash('sha256', $token);
        } else {
            $attributes['next_run_at'] = $automation->trigger === AutomationTrigger::Check ? now() : $this->schedule->next($automation, CarbonImmutable::now());
        }

        $automation->forceFill($attributes)->save();
        $this->bump($automation);

        return $token;
    }

    public function turnOff(Automation $automation): void
    {
        $automation->forceFill(['is_active' => false, 'next_run_at' => null])->save();
        $this->bump($automation);
    }

    /**
     * @throws ValidationException when the automation could not run as it is
     */
    public function assertReady(Automation $automation, User $actor): void
    {
        $errors = [];

        if (trim($automation->name) === '') {
            $errors['name'] = 'Give the automation a name.';
        }

        if (trim($automation->prompt) === '') {
            $errors['prompt'] = 'Say what Yak should do.';
        }

        if ($automation->trigger === AutomationTrigger::Time && ($automation->schedule === null || ! in_array($automation->timezone, timezone_identifiers_list(), true))) {
            $errors['schedule'] = 'Pick when it runs and a time zone.';
        }

        if ($automation->trigger === AutomationTrigger::Check) {
            $errors += $this->checkErrors($automation, $actor);
        }

        if ($automation->claude_account_id !== null) {
            $account = ClaudeAccount::query()->find($automation->claude_account_id);

            if ($account === null || (! $account->isSystem() && $account->owner_user_id !== $actor->id)) {
                $errors['claude_account_id'] = 'Pick a shared account or one of your own.';
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * @return array<string, string>
     */
    private function checkErrors(Automation $automation, User $actor): array
    {
        $check = $automation->check ?? [];
        $connection = Connection::query()->whereKey($check['connectionId'] ?? 0)->first();

        if ($connection === null || ! $this->access->mayUse($actor, $connection)) {
            return ['check' => 'Pick a connection that you may use.'];
        }

        if (! in_array($check['rule']['kind'] ?? null, ['above', 'below', 'change'], true) || ! is_numeric($check['rule']['value'] ?? null) || trim((string) ($check['path'] ?? '')) === '') {
            return ['check' => 'Say where the number is in the answer and when it counts.'];
        }

        if (! is_numeric($check['everyMinutes'] ?? null) || $check['everyMinutes'] < 15 || $check['everyMinutes'] > 1440) {
            return ['check' => 'A check runs every 15 minutes to 24 hours.'];
        }

        $tool = (string) ($check['tool'] ?? '');

        if (! $this->toolKind->isRead($connection, $tool) && ! in_array(ConnectionToolKind::writeName($connection, $tool), $automation->allowed_writes, true)) {
            return ['check' => 'The tool of a check must only read, or be allowed to write on the card.'];
        }

        return [];
    }

    private function bump(Automation $automation): void
    {
        if ($automation->thread_id !== null) {
            ThreadPageRevision::bump($automation->thread_id);
        }
    }
}
