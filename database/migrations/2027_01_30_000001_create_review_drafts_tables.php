<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What a person's review of a pull request holds in Yak: the comments GitHub does not have, the files marked as
     * viewed that GitHub does not know of yet, and the commit of their self-review.
     */
    public function up(): void
    {
        Schema::create('review_drafts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('repository_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('number');
            $table->json('viewed_changes')->nullable();
            $table->text('viewed_error')->nullable();
            $table->string('self_reviewed_sha', 64)->nullable();
            $table->timestamp('self_reviewed_at')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'repository_id', 'number']);
        });

        Schema::create('review_draft_comments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('review_draft_id')->constrained()->cascadeOnDelete();
            $table->uuid('uuid');
            $table->text('place');
            $table->unsignedInteger('start_line')->nullable();
            $table->string('head_sha', 64)->nullable();
            $table->mediumText('body');
            $table->text('quote')->nullable();
            $table->string('github_node_id')->nullable();
            $table->string('state', 16);
            $table->text('error')->nullable();
            $table->timestamps();
            $table->unique(['review_draft_id', 'uuid']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('review_draft_comments');
        Schema::dropIfExists('review_drafts');
    }
};
