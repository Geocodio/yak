<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('review_tuning_suggestions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('yak_task_id')->nullable()->constrained('tasks')->nullOnDelete();
            $table->string('scope');
            $table->string('kind', 24);
            $table->string('title');
            $table->text('why');
            $table->json('change');
            $table->json('evidence');
            $table->string('state', 16)->default('new');
            $table->foreignId('reverts_suggestion_id')->nullable()->constrained('review_tuning_suggestions')->nullOnDelete();
            $table->foreignId('applied_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('applied_at')->nullable();
            $table->foreignId('dismissed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('dismissed_at')->nullable();
            $table->timestamp('reverted_at')->nullable();
            $table->json('baseline')->nullable();
            $table->timestamps();
            $table->index('state');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('review_tuning_suggestions');
    }
};
