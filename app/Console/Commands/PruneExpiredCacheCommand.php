<?php

namespace App\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * The database cache store deletes an expired row only when somebody reads its key again, so what nobody asks for a second
 * time, such as the image of a ticket, would stay for ever.
 */
#[Signature('yak:prune-expired-cache')]
#[Description('Delete expired rows of the database cache')]
class PruneExpiredCacheCommand extends Command
{
    private const int CHUNK = 500;

    public function handle(): int
    {
        $store = config('cache.stores.' . config('cache.default'));
        $pruned = 0;

        if (($store['driver'] ?? null) === 'database') {
            $now = now()->getTimestamp();

            // In parts, so that a large backlog does not lock the table for long.
            do {
                $deleted = DB::connection($store['connection'] ?? null)->table($store['table'])->where('expiration', '<=', $now)->limit(self::CHUNK)->delete();
                $pruned += $deleted;
            } while ($deleted === self::CHUNK);
        }

        $this->components->info("Pruned {$pruned} expired cache row(s).");

        return self::SUCCESS;
    }
}
