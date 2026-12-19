<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('thread_repositories', function (Blueprint $table) {
            $table->string('pull_request_base_branch')->nullable()->after('pull_request_mergeable_state');
            $table->string('conflict_fix_state', 20)->nullable()->after('pull_request_base_branch');
            $table->unsignedBigInteger('conflict_fix_run_id')->nullable()->after('conflict_fix_state');
            $table->string('conflict_fix_head_sha', 40)->nullable()->after('conflict_fix_run_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('thread_repositories', function (Blueprint $table) {
            $table->dropColumn(['pull_request_base_branch', 'conflict_fix_state', 'conflict_fix_run_id', 'conflict_fix_head_sha']);
        });
    }
};
