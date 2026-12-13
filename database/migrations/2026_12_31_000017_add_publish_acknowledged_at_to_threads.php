<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('threads') && ! Schema::hasColumn('threads', 'publish_acknowledged_at')) {
            Schema::table('threads', function (Blueprint $table): void {
                $table->timestamp('publish_acknowledged_at')->nullable();
            });

            // The owner of a private thread with a pull request agreed to the publish when it opened.
            DB::table('threads')->where('visibility', 'private')
                ->where(fn (Builder $published) => $published
                    ->whereIn('id', DB::table('thread_repositories')->whereNotNull('pull_request_url')->select('thread_id'))
                    ->orWhereIn('id', DB::table('tasks')->whereNotNull('pr_url')->whereNotNull('thread_id')->select('thread_id')))
                ->update(['publish_acknowledged_at' => now()]);
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('threads', 'publish_acknowledged_at')) {
            Schema::table('threads', function (Blueprint $table): void {
                $table->dropColumn('publish_acknowledged_at');
            });
        }
    }
};
