<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('automation_follow_ups', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('automation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('automation_run_id')->nullable()->constrained('automation_runs')->nullOnDelete();
            $table->string('repository')->nullable();
            $table->text('why');
            $table->timestamp('due_at');
            $table->timestamp('started_at')->nullable();
            $table->timestamps();

            $table->index(['started_at', 'due_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('automation_follow_ups');
    }
};
