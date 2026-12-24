<?php

namespace App\Jobs\Settings;

use App\Jobs\Concerns\ReportsToActionRun;
use App\Models\OnePasswordVault;
use App\Services\OnePassword\OnePassword;
use App\Services\OnePassword\OnePasswordFailed;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Asks 1Password what a token reaches. A token for exactly one vault is kept; any other one is thrown away, so Yak
 * never holds access that the person did not mean to give.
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

        if ($run === null || $vault === null) {
            $run?->fail('Yak has no 1Password token of yours. Paste one first.');

            return;
        }

        try {
            $reached = $onePassword->vaults($vault->token);

            if (count($reached) !== 1) {
                $vault->delete();
                $run->fail($reached === [] ? 'This token reaches no vault. Make one that can read your Yak vault.' : 'This token reaches ' . count($reached) . ' vaults. Make one for a single vault, so that Yak can never read more.');

                return;
            }

            $vault->forceFill(['vault_id' => $reached[0]['id'], 'name' => $reached[0]['name'], 'broken_at' => null]);
            $itemsCount = count($onePassword->items($vault));
            $vault->forceFill(['items_count' => $itemsCount, 'checked_at' => now()])->save();
            $run->succeed();
        } catch (OnePasswordFailed $failure) {
            if ($failure->reason === 'token') {
                $vault->getOriginal('vault_id') === null ? $vault->delete() : $vault->forceFill(['broken_at' => now()])->save();
            }

            $run->fail($failure->getMessage());
        }
    }
}
