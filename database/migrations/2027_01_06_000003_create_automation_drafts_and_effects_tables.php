<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('automation_drafts', function (Blueprint $table): void {
            $table->id();
            $table->string('public_id', 8)->unique();
            $table->foreignId('automation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('automation_run_id')->nullable()->constrained('automation_runs')->nullOnDelete();
            $table->string('kind', 16);
            $table->string('title');
            $table->string('key')->nullable();
            $table->json('payload');
            $table->string('state', 16)->default('waiting');
            $table->foreignId('thread_id')->nullable()->constrained('threads')->nullOnDelete();
            $table->foreignId('decided_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('skip_reason')->nullable();
            $table->timestamp('expires_at');
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();

            $table->index(['automation_id', 'state']);
            $table->index(['state', 'expires_at']);
        });

        Schema::create('automation_effects', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('automation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('automation_run_id')->nullable()->constrained('automation_runs')->nullOnDelete();
            $table->string('kind', 32);
            $table->string('subject_type', 32);
            $table->string('subject_ref');
            $table->json('detail')->nullable();
            $table->boolean('can_undo')->default(false);
            $table->timestamp('undone_at')->nullable();
            $table->foreignId('undone_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['automation_id', 'id']);
            $table->index(['automation_run_id', 'kind']);
            $table->index(['subject_type', 'subject_ref']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('automation_effects');
        Schema::dropIfExists('automation_drafts');
    }
};
