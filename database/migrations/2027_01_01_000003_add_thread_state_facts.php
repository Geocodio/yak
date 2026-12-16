<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('thread_repositories', function (Blueprint $table): void {
            $table->json('pull_request_requested_reviewers')->nullable();
            $table->json('pull_request_reviewed_marks')->nullable();
            $table->boolean('base_has_required_checks')->nullable();
        });

        Schema::table('threads', function (Blueprint $table): void {
            $table->timestamp('last_pull_request_event_at')->nullable();
        });

        Schema::table('users', function (Blueprint $table): void {
            $table->unsignedTinyInteger('dust_after_days')->default(7);
            $table->string('thread_list_grouping', 8)->default('state');
            $table->json('thread_list_collapsed')->nullable();
        });

        Schema::table('thread_list_views', function (Blueprint $table): void {
            $table->string('grouping', 8)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('thread_list_views', function (Blueprint $table): void {
            $table->dropColumn('grouping');
        });

        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn(['dust_after_days', 'thread_list_grouping', 'thread_list_collapsed']);
        });

        Schema::table('threads', function (Blueprint $table): void {
            $table->dropColumn('last_pull_request_event_at');
        });

        Schema::table('thread_repositories', function (Blueprint $table): void {
            $table->dropColumn(['pull_request_requested_reviewers', 'pull_request_reviewed_marks', 'base_has_required_checks']);
        });
    }
};
