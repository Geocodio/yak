<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('step_holds', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('thread_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('task_run_id')->nullable();
            $table->unsignedInteger('runner_generation');
            $table->string('tool_use_id');
            $table->string('tool_name');
            $table->json('tool_input');
            $table->string('kind', 20);
            $table->text('reason')->nullable();
            $table->string('title')->nullable();
            $table->text('result_said')->nullable();
            $table->string('source', 40)->nullable();
            $table->string('similar_scope')->nullable();
            // Who may answer, decided when the step is held: 'writers' of the repository, or 'drivers' of the thread
            // where nobody who could see it could write. Later changes to visibility or shares do not move it.
            $table->string('answerable_by', 10)->default('writers');
            // For 'drivers': the people who could drive the thread then. Someone who gains access later never answers.
            $table->json('answerer_ids')->nullable();
            // The message that answers the step, once answered: only it passes the gate until it reaches Claude.
            $table->uuid('reply_message_uuid')->nullable()->index();
            $table->string('answer', 20)->nullable();
            $table->unsignedBigInteger('answered_by_user_id')->nullable();
            $table->timestamp('answered_at')->nullable();
            $table->unsignedBigInteger('reply_message_id')->nullable();
            $table->timestamps();

            $table->unique(['thread_id', 'tool_use_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('step_holds');
    }
};
