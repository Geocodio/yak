<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The review loop's state and the numeric GitHub id of review authors. Every column is nullable, so the previous
 * release keeps working against the new schema.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('thread_repositories', function (Blueprint $table) {
            $table->unsignedTinyInteger('review_rounds')->nullable();
            $table->string('review_stopped_for', 24)->nullable();
            $table->string('review_notified_for', 24)->nullable();
            $table->string('review_bypass', 48)->nullable();
        });

        Schema::table('review_address_items', function (Blueprint $table) {
            $table->json('choice')->nullable();
            $table->string('request', 191)->nullable();
            $table->foreignId('requested_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->json('comment_authors')->nullable();
        });

        Schema::table('pr_review_findings', function (Blueprint $table) {
            $table->unsignedBigInteger('repeats_finding_id')->nullable();
        });

        Schema::table('review_address_rounds', function (Blueprint $table) {
            $table->json('pushed_shas')->nullable();
        });

        foreach (['pr_teammate_reviews', 'pr_teammate_review_threads'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->unsignedBigInteger('author_github_id')->nullable();
                // The last verdict of AllowedPeople at sync time. Pages show it; it never starts work.
                $table->boolean('author_permitted')->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (['pr_teammate_reviews', 'pr_teammate_review_threads'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropColumn(['author_github_id', 'author_permitted']);
            });
        }

        Schema::table('review_address_rounds', function (Blueprint $table) {
            $table->dropColumn('pushed_shas');
        });

        Schema::table('pr_review_findings', function (Blueprint $table) {
            $table->dropColumn('repeats_finding_id');
        });

        Schema::table('review_address_items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('requested_by_user_id');
            $table->dropColumn(['choice', 'request', 'comment_authors']);
        });

        Schema::table('thread_repositories', function (Blueprint $table) {
            $table->dropColumn(['review_rounds', 'review_stopped_for', 'review_notified_for', 'review_bypass']);
        });
    }
};
