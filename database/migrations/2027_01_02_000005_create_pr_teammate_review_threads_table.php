<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pr_teammate_review_threads', function (Blueprint $table): void {
            $table->id();
            $table->string('repo');
            $table->unsignedInteger('pr_number');
            $table->string('pr_url');
            $table->string('github_thread_id');
            $table->unsignedBigInteger('github_comment_id');
            $table->unsignedBigInteger('github_review_id')->nullable();
            $table->string('author_login');
            $table->string('review_state', 24)->nullable();
            $table->text('body');
            $table->string('file_path')->nullable();
            $table->unsignedInteger('line_number')->nullable();
            $table->text('diff_hunk')->nullable();
            $table->string('url')->nullable();
            $table->boolean('is_resolved')->default(false);
            $table->boolean('is_outdated')->default(false);
            $table->string('resolved_by_login')->nullable();
            $table->json('comments');
            $table->timestamp('commented_at')->nullable();
            $table->timestamp('last_commented_at')->nullable();
            $table->timestamps();
            $table->unique(['pr_url', 'github_thread_id']);
            $table->index(['pr_url', 'is_resolved']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pr_teammate_review_threads');
    }
};
