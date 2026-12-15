<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('action_runs', function (Blueprint $table): void {
            $table->id();
            $table->morphs('subject');
            $table->string('kind', 64);
            $table->string('status', 16)->default('pending');
            $table->text('message')->nullable();
            $table->json('result')->nullable();
            $table->foreignId('started_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('heartbeat_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['subject_type', 'subject_id', 'kind', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('action_runs');
    }
};
