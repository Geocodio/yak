<?php

namespace App\Services\ClaudeAccounts;

use App\Mail\AccountProblemMail;
use App\Models\ClaudeAccount;
use App\Models\User;
use App\Services\PersonMessages;
use Carbon\CarbonImmutable;

/**
 * Tells people their Claude account needs attention with a Slack direct message
 * and an email.
 * The notification system is bound to a task, which an account event has none
 * of, so this sends the direct message itself and honours the per-user off
 * switch. Messages carry the account name and a link to Settings > Claude
 * accounts, never the kind, the secret, the error body or repository names.
 */
class AccountNotifier
{
    public function invalid(ClaudeAccount $account): void
    {
        app(PersonMessages::class)->send($this->owners($account), "Claude account \"{$account->name}\" stopped working. Paste a new token to fix it: {$this->link()}", new AccountProblemMail("Claude account \"{$account->name}\" stopped working", 'Needs a new token', 'Paste a new token to fix it.'), 'Claude account');
    }

    public function usageLimit(ClaudeAccount $account, ?CarbonImmutable $resetsAt, ?User $driver): void
    {
        $when = $resetsAt !== null ? ' It resets ' . $resetsAt->diffForHumans() . '.' : '';

        $people = collect([...$this->owners($account), ...($driver !== null ? [$driver] : [])])->unique('id');

        foreach ($people as $person) {
            $name = $account->nameFor($person);

            app(PersonMessages::class)->send(
                [$person],
                "Claude account \"{$name}\" hit its usage limit.{$when} {$this->link()}",
                new AccountProblemMail("Claude account \"{$name}\" hit its usage limit", 'Usage limit', $when === '' ? 'Open Claude accounts to see its usage.' : trim($when)),
                'Claude account',
            );
        }
    }

    public function weeklyUsage(ClaudeAccount $account, CarbonImmutable $resetsAt, ?ClaudeAccount $fallback): void
    {
        $next = $fallback === null ? 'work on it stops until then' : "new team work moves to \"{$fallback->nameFor($account->owner)}\"";
        $when = "It resets {$resetsAt->format('D, M j, g:i A T')}. When it reaches the limit, {$next}.";

        app(PersonMessages::class)->send($this->owners($account), "Claude account \"{$account->name}\" has used 90% of its weekly limit. {$when} {$this->link()}", new AccountProblemMail("Claude account \"{$account->name}\" has used 90% of its weekly limit", 'Usage warning', $when), 'Claude account');
    }

    public function expiringSoon(ClaudeAccount $account): void
    {
        app(PersonMessages::class)->send($this->owners($account), "Claude account \"{$account->name}\" expires soon. Replace its token before it stops working: {$this->link()}", new AccountProblemMail("Claude account \"{$account->name}\" expires soon", 'Expires soon', 'Replace its token before it stops working.'), 'Claude account');
    }

    public function expired(ClaudeAccount $account): void
    {
        app(PersonMessages::class)->send($this->owners($account), "Claude account \"{$account->name}\" has expired. Paste a new token to fix it: {$this->link()}", new AccountProblemMail("Claude account \"{$account->name}\" has expired", 'Needs a new token', 'Paste a new token to fix it.'), 'Claude account');
    }

    /**
     * The person whose account it is, or the admins for a shared one.
     *
     * @return list<User>
     */
    public function owners(ClaudeAccount $account): array
    {
        if ($account->owner !== null) {
            return [$account->owner];
        }

        return array_values(User::query()->admins()->get()->all());
    }

    private function link(): string
    {
        return route('settings.claude-accounts');
    }
}
