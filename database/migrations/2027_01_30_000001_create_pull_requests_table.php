<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pull_requests', function (Blueprint $table) {
            $table->id();
            $table->string('repo');
            $table->unsignedInteger('number');
            $table->string('title', 1024);
            $table->string('url', 1024);
            $table->string('author_login');
            $table->string('state', 16)->default('open')->index();
            $table->boolean('is_draft')->default(false);
            $table->string('head_ref');
            $table->string('head_sha', 64);
            $table->string('base_ref');
            $table->unsignedInteger('additions')->default(0);
            $table->unsignedInteger('deletions')->default(0);
            $table->unsignedInteger('changed_files')->default(0);
            $table->unsignedInteger('commits')->default(0);
            $table->string('checks', 16)->nullable();
            $table->json('requested_reviewers')->nullable();
            $table->json('assignees')->nullable();
            $table->json('reviews')->nullable();
            $table->json('linear_issues')->nullable();
            $table->json('unsent_comments')->nullable();
            $table->timestamp('opened_at')->nullable();
            $table->timestamp('github_updated_at')->nullable();
            $table->timestamps();

            $table->unique(['repo', 'number']);
        });

        Schema::table('repositories', function (Blueprint $table) {
            $table->timestamp('pull_requests_synced_at')->nullable();
        });

        Schema::table('users', function (Blueprint $table) {
            $table->json('review_list_views')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pull_requests');
        Schema::table('repositories', fn (Blueprint $table) => $table->dropColumn('pull_requests_synced_at'));
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('review_list_views'));
    }
};
