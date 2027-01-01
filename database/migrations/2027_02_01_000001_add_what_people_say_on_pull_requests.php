<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Comments on the pull request itself, what Yak reads in everything people write there, and when GitHub answered last.
 * Every new column is nullable, so the previous release keeps working against the new schema.
 */
return new class extends Migration
{
    private const READ_TABLES = ['pr_teammate_reviews', 'pr_teammate_review_threads'];

    public function up(): void
    {
        Schema::create('pr_teammate_comments', function (Blueprint $table): void {
            $table->id();
            $table->string('repo');
            $table->unsignedInteger('pr_number');
            $table->string('pr_url');
            $table->unsignedBigInteger('github_comment_id');
            $table->string('author_login');
            $table->unsignedBigInteger('author_github_id')->nullable();
            $table->boolean('author_permitted')->nullable();
            // GitHub counts 65,536 characters, which can take four times as many bytes.
            $table->mediumText('body');
            $table->string('url')->nullable();
            $table->timestamp('commented_at')->nullable();
            $table->string('intent', 16)->nullable();
            $table->string('clash', 64)->nullable();
            $table->string('read_hash', 40)->nullable();
            $table->timestamps();
            $table->unique(['pr_url', 'github_comment_id']);
        });

        foreach (self::READ_TABLES as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->string('intent', 16)->nullable();
                $table->string('clash', 64)->nullable();
                $table->string('read_hash', 40)->nullable();
            });
        }

        // For the same reason. A code hunk holds every line of a new file above the comment. They stay wide after a
        // rollback, since a long text does not fit the old column.
        Schema::table('pr_teammate_reviews', fn (Blueprint $table) => $table->mediumText('body')->nullable()->change());
        Schema::table('pr_teammate_review_threads', function (Blueprint $table): void {
            $table->mediumText('body')->change();
            $table->mediumText('diff_hunk')->nullable()->change();
        });

        // What is stored already was treated as a request, or as nothing for Yak to do. It keeps that meaning.
        DB::table('pr_teammate_review_threads')->update(['intent' => 'request']);
        DB::table('pr_teammate_reviews')->where('state', 'changes_requested')->update(['intent' => 'request']);
        DB::table('pr_teammate_reviews')->where('state', '!=', 'changes_requested')->update(['intent' => 'note']);

        Schema::table('review_address_items', function (Blueprint $table): void {
            $table->mediumText('released_text')->nullable();
        });

        Schema::table('thread_repositories', function (Blueprint $table): void {
            $table->timestamp('feedback_synced_at')->nullable();
            $table->timestamp('feedback_sync_failed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('thread_repositories', function (Blueprint $table): void {
            $table->dropColumn(['feedback_synced_at', 'feedback_sync_failed_at']);
        });

        Schema::table('review_address_items', function (Blueprint $table): void {
            $table->dropColumn('released_text');
        });

        foreach (self::READ_TABLES as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->dropColumn(['intent', 'clash', 'read_hash']);
            });
        }

        Schema::dropIfExists('pr_teammate_comments');
    }
};
