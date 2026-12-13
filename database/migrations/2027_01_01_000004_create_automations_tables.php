<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('automations')) {
            Schema::create('automations', function (Blueprint $table) {
                $table->id();
                $table->string('public_id', 8)->unique();
                $table->string('name', 120);
                $table->text('prompt');
                $table->string('trigger', 16);
                $table->json('schedule')->nullable();
                $table->string('timezone')->nullable();
                $table->string('call_token_hash', 64)->nullable()->unique();
                $table->json('check')->nullable();
                $table->string('repository')->nullable();
                $table->foreignId('claude_account_id')->nullable()->constrained()->nullOnDelete();
                $table->string('model')->nullable();
                $table->string('effort')->nullable();
                $table->json('tell_user_ids')->nullable();
                $table->json('allowed_writes')->nullable();
                $table->unsignedTinyInteger('daily_limit')->default(4);
                $table->boolean('is_active')->default(false);
                $table->boolean('is_draft')->default(true);
                $table->string('paused_reason')->nullable();
                $table->timestamp('next_run_at')->nullable()->index();
                $table->json('check_state')->nullable();
                $table->foreignId('thread_id')->nullable()->constrained()->nullOnDelete();
                $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('automation_runs')) {
            Schema::create('automation_runs', function (Blueprint $table) {
                $table->id();
                $table->foreignId('automation_id')->constrained()->cascadeOnDelete();
                $table->foreignId('thread_id')->nullable()->constrained()->nullOnDelete();
                $table->unsignedBigInteger('task_run_id')->nullable();
                $table->string('reason', 16);
                $table->string('state', 16);
                $table->string('headline')->nullable();
                $table->double('reading')->nullable();
                $table->text('payload')->nullable();
                $table->string('incident_key', 64)->nullable();
                $table->timestamp('started_at')->nullable();
                $table->timestamp('finished_at')->nullable();
                $table->timestamps();

                $table->index(['automation_id', 'id']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('automation_runs');
        Schema::dropIfExists('automations');
    }
};
