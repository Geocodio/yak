<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('co_owner_requests') && ! Schema::hasColumn('co_owner_requests', 'judged_commit_sha')) {
            Schema::table('co_owner_requests', function (Blueprint $table): void {
                $table->string('judged_commit_sha')->nullable();
            });
        }

        // The row whose branch the request judged; null for a request that the task's own pull request job made.
        if (Schema::hasTable('co_owner_requests') && ! Schema::hasColumn('co_owner_requests', 'thread_repository_id')) {
            Schema::table('co_owner_requests', function (Blueprint $table): void {
                $table->unsignedBigInteger('thread_repository_id')->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (['judged_commit_sha', 'thread_repository_id'] as $column) {
            if (Schema::hasColumn('co_owner_requests', $column)) {
                Schema::table('co_owner_requests', fn (Blueprint $table) => $table->dropColumn($column));
            }
        }
    }
};
