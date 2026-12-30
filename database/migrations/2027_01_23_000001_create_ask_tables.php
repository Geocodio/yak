<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ask_sessions', function (Blueprint $table) {
            $table->id();
            // Kept without its person, so the sweep still ends what runs for it.
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('claude_account_id')->nullable()->constrained()->nullOnDelete();
            $table->string('room', 64);
            $table->string('model', 64);
            $table->decimal('cost_usd', 10, 4)->default(0);
            // The question Claude works on, also after the person stopped it, until its last line came.
            $table->unsignedBigInteger('ask_message_id')->nullable();
            // Generation and sequence of the last result line that was saved: a line can come twice.
            $table->json('finished_line')->nullable();
            $table->dateTime('last_used_at');
            // Set when Claude was told to start. Without it the worker died while it made the session.
            $table->dateTime('opened_at')->nullable();
            $table->dateTime('ended_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'ended_at']);
        });

        Schema::create('ask_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('state', 16);
            $table->longText('question');
            $table->longText('answer')->nullable();
            $table->string('activity', 120)->nullable();
            $table->string('failure', 32)->nullable();
            $table->dateTime('retry_at')->nullable();
            $table->text('page_path')->nullable();
            $table->text('page_title')->nullable();
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->boolean('is_new_session')->default(false);
            $table->unsignedBigInteger('asked_at_ms');
            $table->unsignedInteger('first_sign_ms')->nullable();
            $table->unsignedInteger('first_word_ms')->nullable();
            $table->unsignedInteger('answer_ms')->nullable();
            $table->dateTime('finished_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'state']);
            $table->index('created_at');
        });

        Schema::create('ask_sandboxes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('repository_id')->constrained()->cascadeOnDelete();
            $table->string('container', 64)->unique();
            $table->string('state', 16);
            $table->dateTime('last_used_at');
            $table->timestamps();

            $table->unique(['user_id', 'repository_id']);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->foreignId('ask_claude_account_id')->nullable()->constrained('claude_accounts')->nullOnDelete();
        });

        Schema::table('connection_calls', function (Blueprint $table) {
            $table->boolean('is_private')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('connection_calls', function (Blueprint $table) {
            $table->dropColumn('is_private');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('ask_claude_account_id');
        });

        Schema::dropIfExists('ask_sandboxes');
        Schema::dropIfExists('ask_messages');
        Schema::dropIfExists('ask_sessions');
    }
};
