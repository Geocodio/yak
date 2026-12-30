<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A question about a place in a review is a question of Ask Yak that stays out of the conversation.
        Schema::table('ask_messages', function (Blueprint $table) {
            $table->foreignId('review_repository_id')->nullable()->constrained('repositories')->cascadeOnDelete();
            $table->unsignedInteger('review_number')->nullable();
            $table->text('review_place')->nullable();
            $table->mediumText('review_quote')->nullable();

            $table->index(['user_id', 'review_repository_id', 'review_number']);
        });

        Schema::table('ask_sessions', function (Blueprint $table) {
            $table->string('review_key', 64)->nullable();
            $table->string('review_head_sha', 40)->nullable();
        });

        // The new index comes first: the foreign key of user_id needs one of the two at all times.
        Schema::table('ask_sandboxes', function (Blueprint $table) {
            $table->unsignedInteger('pull_request_number')->default(0);
            $table->string('head_sha', 40)->nullable();
            $table->unique(['user_id', 'repository_id', 'pull_request_number']);
        });

        Schema::table('ask_sandboxes', function (Blueprint $table) {
            $table->dropUnique(['user_id', 'repository_id']);
        });
    }

    public function down(): void
    {
        // Without its pull request, a question about a review would join the person's conversation.
        DB::table('ask_messages')->whereNotNull('review_repository_id')->delete();

        // The old index allows one sandbox per repository. The sweep deletes the containers of these rows.
        DB::table('ask_sandboxes')->where('pull_request_number', '>', 0)->delete();

        Schema::table('ask_sandboxes', function (Blueprint $table) {
            $table->unique(['user_id', 'repository_id']);
            $table->dropUnique(['user_id', 'repository_id', 'pull_request_number']);
            $table->dropColumn(['pull_request_number', 'head_sha']);
        });

        Schema::table('ask_sessions', function (Blueprint $table) {
            $table->dropColumn(['review_key', 'review_head_sha']);
        });

        Schema::table('ask_messages', function (Blueprint $table) {
            $table->dropIndex(['user_id', 'review_repository_id', 'review_number']);
            $table->dropConstrainedForeignId('review_repository_id');
            $table->dropColumn(['review_number', 'review_place', 'review_quote']);
        });
    }
};
