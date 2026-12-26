<?php

namespace App\Jobs\Settings;

use App\Jobs\Concerns\ReportsToActionRun;
use App\Models\OnePasswordVault;
use App\Services\OnePassword\OnePassword;
use App\Services\OnePassword\OnePasswordFailed;
use Closure;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

/**
 * Asks 1Password what a token reaches. A token for exactly one vault is kept; any other one is thrown away, so Yak
 * never holds access that the person did not mean to give. A new token takes the place of the old one only when it works.
 */
class CheckOnePasswordVaultJob implements ShouldQueue
{
    use Queueable, ReportsToActionRun;

    public const string RUN_KIND = 'one-password.check';

    public int $tries = 1;

    public int $timeout = 90;

    public function __construct(public readonly int $userId, public readonly int $actionRunId)
    {
        $this->onQueue('default');
    }

    public function handle(OnePassword $onePassword): void
    {
        $run = $this->pendingRun();
        $vault = OnePasswordVault::query()->where('user_id', $this->userId)->first();
        $token = $vault->pending_token ?? $vault?->token;

        if ($run === null || $token === null) {
            $run?->fail('Yak has no 1Password token of yours. Paste one first.');

            return;
        }

        try {
            $reached = $onePassword->vaults($token);

            if (count($reached) !== 1) {
                $this->settle($token, fn (OnePasswordVault $stored) => $this->reject($stored));
                $run->fail($reached === [] ? 'This token reaches no vault. Make one that can read your Yak vault.' : 'This token reaches ' . count($reached) . ' vaults. Make one for a single vault, so that Yak can never read more.');

                return;
            }

            $found = ['vault_id' => $reached[0]['id'], 'name' => $reached[0]['name']];
            $itemsCount = count($onePassword->items(new OnePasswordVault(['token' => $token, ...$found])));
            $this->settle($token, fn (OnePasswordVault $stored) => $stored->forceFill([...$found, 'token' => $token, 'pending_token' => null, 'items_count' => $itemsCount, 'checked_at' => now(), 'broken_at' => null])->save());
            $run->succeed();
        } catch (OnePasswordFailed $failure) {
            $this->settle($token, fn (OnePasswordVault $stored) => match (true) {
                $stored->pending_token !== null => $this->reject($stored),
                $failure->reason === 'token' => $stored->forceFill(['broken_at' => now()])->save(),
                default => null,
            });
            $run->fail($failure->getMessage());
        }
    }

    /**
     * Writes the outcome, unless the person removed the token or pasted another one while 1Password was asked.
     *
     * @param  Closure(OnePasswordVault): mixed  $write
     */
    private function settle(#[\SensitiveParameter] string $token, Closure $write): void
    {
        DB::transaction(function () use ($token, $write): void {
            $stored = OnePasswordVault::query()->where('user_id', $this->userId)->lockForUpdate()->first();

            if ($stored !== null && ($stored->pending_token ?? $stored->token) === $token) {
                $write($stored);
            }
        });
    }

    /** Throws the checked token away. A token that worked before it stays. */
    private function reject(OnePasswordVault $stored): void
    {
        if ($stored->pending_token === null || $stored->token === null) {
            $stored->delete();

            return;
        }

        $stored->forceFill(['pending_token' => null])->save();
    }
}
