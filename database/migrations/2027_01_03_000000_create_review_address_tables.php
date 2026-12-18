<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One line of an address turn's plan: a Yak finding, a teammate's review thread or a changes-requested body.
        Schema::create('review_address_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('thread_id')->constrained('threads')->cascadeOnDelete();
            $table->unsignedBigInteger('task_run_id')->nullable()->index();
            $table->string('repo');
            $table->unsignedInteger('pr_number');
            $table->string('pr_url');
            $table->string('item_key', 64);
            $table->string('kind', 24);
            $table->string('source', 16);
            $table->string('author_login')->nullable();
            $table->string('severity', 16)->nullable();
            $table->boolean('is_question')->default(false);
            $table->string('file_path')->nullable();
            $table->unsignedInteger('line_number')->nullable();
            $table->string('summary', 300);
            $table->string('status', 16)->default('queued');
            $table->string('why', 300)->nullable();
            $table->string('sha', 64)->nullable();
            $table->boolean('as_suggested')->default(false);
            $table->text('reply_body')->nullable();
            $table->string('reply_status', 16)->nullable();
            $table->unsignedBigInteger('reply_github_id')->nullable();
            $table->string('reply_error')->nullable();
            $table->foreignId('reply_decided_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('taken_off_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['task_run_id', 'item_key']);
            $table->index(['thread_id', 'pr_url']);
        });

        // The review question card of a thread: its steps and the answers people gave, kept on the server.
        Schema::create('review_question_cards', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('thread_id')->constrained('threads')->cascadeOnDelete();
            $table->unsignedBigInteger('task_run_id')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->json('steps');
            $table->string('state', 16)->default('open');
            $table->string('closed_reason')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->foreignId('sent_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['thread_id', 'state']);
        });

        // What an address turn did to one pull request, and what comes after it: the next review and the re-requests.
        Schema::create('review_address_rounds', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('thread_id')->constrained('threads')->cascadeOnDelete();
            $table->unsignedBigInteger('task_run_id')->nullable();
            $table->string('repo');
            $table->unsignedInteger('pr_number');
            $table->string('pr_url')->index();
            $table->string('tier', 16)->nullable();
            $table->string('state', 16);
            $table->string('sha', 64)->nullable();
            $table->boolean('tests_passed')->nullable();
            $table->unsignedInteger('fixed_count')->default(0);
            $table->unsignedInteger('skipped_count')->default(0);
            $table->unsignedInteger('open_count')->default(0);
            $table->json('teammates')->nullable();
            $table->timestamp('rerequested_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('review_address_rounds');
        Schema::dropIfExists('review_question_cards');
        Schema::dropIfExists('review_address_items');
    }
};
