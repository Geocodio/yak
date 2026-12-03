<?php

use App\Jobs\BackfillPullRequestDescriptionsJob;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

return new class extends Migration
{
    /**
     * Queues the one-time rebuild of every open pull request's description. The job is queued once the
     * migration has committed, and a queue that cannot be reached is logged instead of failing the deploy.
     * The job waits five minutes because workers of the previous release do not know the new job classes
     * and are gone by then. `php artisan yak:backfill-pr-descriptions` runs the same backfill by hand. Only
     * production queues it, so a local or staging database never rewrites the descriptions of real pull requests.
     */
    public function up(): void
    {
        if (! app()->environment('production')) {
            return;
        }

        DB::afterCommit(function (): void {
            try {
                BackfillPullRequestDescriptionsJob::dispatch()->delay(now()->addMinutes(5));
            } catch (Throwable $exception) {
                Log::channel('yak')->warning('Could not queue the pull request description backfill', ['error' => $exception->getMessage()]);
            }
        });
    }

    public function down(): void {}
};
