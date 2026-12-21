<?php

namespace App\Services\Automations;

use App\Enums\AutomationTrigger;
use App\Enums\RepositoryMode;
use App\Http\Middleware\EnsureNotDesktopSession;
use App\Models\Automation;
use App\Models\ClaudeAccount;
use App\Models\Connection;
use App\Models\User;
use App\Services\ClaudeAccounts\ClaudeAccountResolver;
use App\Services\Connections\ConnectionAccess;
use App\Services\Threads\ThreadPageRevision;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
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
        private readonly AutomationAccess $automationAccess,
        private readonly ClaudeAccountResolver $accounts,
        private readonly AutomationVersions $versions,
    ) {}

    /**
     * @param  string|null  $revision  the {@see Automation::revision()} that the card showed
     * @param  list<string>  $allowedWrites  what the person allowed on the card; without it nothing is allowed
     * @param  bool  $mayIssueCallAddress  false in a Mac session: a call address would keep working after the Mac is removed
     * @param  bool|null  $isPrivate  who it is for, when the card asked; null keeps what it has
     * @param  string|null  $timezone  where the person is; used when the automation names no time zone
     * @return string|null the secret address token of a call automation; it is shown once, only its hash is kept
     *
     * @throws AuthorizationException when the person may not change it
     * @throws ValidationException when the automation is not ready to run, or is not what the person looked at
     */
    public function turnOn(Automation $automation, User $actor, ?string $revision, array $allowedWrites = [], bool $mayIssueCallAddress = true, ?bool $isPrivate = null, ?string $timezone = null): ?string
    {
        $token = DB::transaction(function () use ($automation, $actor, $revision, $allowedWrites, $mayIssueCallAddress, $isPrivate, $timezone): ?string {
            $locked = $this->lockAsSeen($automation, $actor, $revision);

            if (! $mayIssueCallAddress && $locked->trigger === AutomationTrigger::Call) {
                EnsureNotDesktopSession::refuse(request());
            }

            $locked->forceFill(['allowed_writes' => $allowedWrites, 'timezone' => $locked->timezone ?? $timezone ?? config('app.timezone'), 'is_private' => $isPrivate ?? $locked->is_private]);
            $this->settleWhoItIsFor($locked, $actor);

            $token = $this->turnOnLocked($locked, $actor);
            $this->versions->snapshot($locked, $actor);
            $locked->forceFill(['consented_version_id' => $locked->current_version_id])->save();

            return $token;
        });
        $this->bump($automation);

        return $token;
    }

    private function turnOnLocked(Automation $automation, User $actor): ?string
    {
        $this->assertReady($automation, $actor);

        $token = null;
        // The pause checks count only what happened after this, so a person who turns it back on gives it a fresh start,
        // and turning it on is attending to it.
        $attributes = ['created_by_user_id' => $actor->id, 'is_draft' => false, 'is_active' => true, 'paused_reason' => null, 'next_run_at' => null, 'resumed_at' => now(), 'last_attended_at' => now()];

        if ($automation->trigger === AutomationTrigger::Call) {
            $token = Str::random(40);
            $attributes['call_token_hash'] = hash('sha256', $token);
        } elseif ($automation->trigger !== AutomationTrigger::Event) {
            // An event automation runs when its events arrive, never on a clock.
            $attributes['next_run_at'] = $automation->trigger === AutomationTrigger::Check ? now() : $this->schedule->next($automation, CarbonImmutable::now());
        }

        $automation->forceFill($attributes)->save();

        return $token;
    }

    /**
     * The automation as the person saw it, ready for one run that they start by hand. A run acts as the person who
     * turned on exactly this version, so an automation that is off runs only for that person. A try of a draft that a
     * thread proposed leaves the draft to everybody in the thread.
     *
     * @throws AuthorizationException|ValidationException
     */
    public function readyForTry(Automation $automation, User $actor, ?string $revision): Automation
    {
        return DB::transaction(function () use ($automation, $actor, $revision): Automation {
            $locked = $this->lockAsSeen($automation, $actor, $revision);
            $this->assertReady($locked, $actor);

            if ($locked->built_in !== null) {
                throw ValidationException::withMessages(['automation' => 'A built-in runs on its own triggers, so it cannot be tried by hand.']);
            }

            if (! $locked->is_active && $locked->created_by_user_id !== null && $locked->created_by_user_id !== $actor->id) {
                throw ValidationException::withMessages(['automation' => 'Only the person it acts for can run it while it is off. Turn it on yourself first.']);
            }

            return $locked;
        });
    }

    /**
     * Locks the row, so nobody changes it between the look and the click: not the agent, not another person.
     *
     * @throws AuthorizationException when the person may not change it
     * @throws ValidationException when it is no longer what the person looked at
     */
    private function lockAsSeen(Automation $automation, User $actor, ?string $revision): Automation
    {
        $locked = Automation::query()->lockForUpdate()->findOrFail($automation->id);

        if (! $this->automationAccess->canChange($locked, $actor)) {
            throw new AuthorizationException('You may not change this automation.');
        }

        if ($revision !== $locked->revision()) {
            throw ValidationException::withMessages(['revision' => 'This ' . ($locked->is_draft ? 'draft' : 'automation') . ' changed. Look at it again.']);
        }

        return $locked;
    }

    /**
     * Call it on an automation that is filled but not saved: it holds the rules between who it is for and its account.
     *
     * @throws ValidationException when the person may not make that choice
     */
    public function settleWhoItIsFor(Automation $automation, User $actor): void
    {
        if ($automation->is_private) {
            if ($automation->isDirty('is_private') && ! $this->automationAccess->mayMakePrivate($automation, $actor)) {
                throw ValidationException::withMessages(['isPrivate' => 'Only the person who set it up can keep it to themselves.']);
            }

            return;
        }

        $account = $automation->claude_account_id === null ? null : ClaudeAccount::query()->find($automation->claude_account_id);

        if ($account === null || $account->isSystem()) {
            return;
        }

        if (! $automation->isDirty('is_private')) {
            throw ValidationException::withMessages(['claudeAccountId' => 'An automation for the team runs on a shared account.']);
        }

        $automation->claude_account_id = null;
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

        if ($automation->trigger === AutomationTrigger::Time && (($automation->schedule === null && $automation->built_in === null) || ($automation->timezone !== null && ! in_array($automation->timezone, AutomationSchedule::timezones(), true)))) {
            $errors['schedule'] = 'Pick when it runs and a time zone.';
        }

        // A copy or an earlier version can carry all repositories, which only an admin may pick.
        if ($automation->built_in === null && $automation->repository_mode === RepositoryMode::All && ! $actor->isAdmin()) {
            $errors['repository_mode'] = 'Only an admin can run it in all repositories. Pick the repositories it runs in.';
        }

        if ($automation->trigger === AutomationTrigger::Check) {
            $errors += $this->checkErrors($automation, $actor);
        }

        if ($automation->trigger === AutomationTrigger::Event && ($automation->event_trigger['kinds'] ?? []) === []) {
            $errors['event_trigger'] = 'Pick at least one thing that starts it.';
        }

        if ($automation->claude_account_id !== null) {
            $account = ClaudeAccount::query()->find($automation->claude_account_id);

            if ($account === null || (! $account->isSystem() && $account->owner_user_id !== $actor->id)) {
                $errors['claude_account_id'] = 'Pick a shared account or one of your own.';
            }
        }

        if (! $automation->is_private && $automation->resolveAccount($this->accounts, null)->account === null) {
            $errors['claude_account_id'] ??= 'An automation for the team needs a shared Claude account. An admin can add one.';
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
