<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What the review loop needs to time its steps: when the pull request's head last moved, when a person last acted on
 * the loop, the fix turn that is not finished yet, and the head it started from. All nullable, so the previous release keeps working.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('thread_repositories', function (Blueprint $table) {
            $table->timestamp('pull_request_head_moved_at')->nullable();
            $table->timestamp('review_acted_at')->nullable();
            $table->unsignedBigInteger('review_fix_run_id')->nullable();
            $table->string('review_fix_base_sha', 64)->nullable();
            $table->boolean('review_fix_is_clean')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('thread_repositories', function (Blueprint $table) {
            $table->dropColumn(['pull_request_head_moved_at', 'review_acted_at', 'review_fix_run_id', 'review_fix_base_sha', 'review_fix_is_clean']);
        });
    }
};
