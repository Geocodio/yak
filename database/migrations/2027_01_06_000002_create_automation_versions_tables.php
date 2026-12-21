<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('automation_versions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('automation_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('number');
            $table->json('card');
            $table->string('card_hash', 40);
            $table->string('consent_hash', 40);
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('note')->nullable();
            $table->foreignId('source_run_id')->nullable()->constrained('automation_runs')->nullOnDelete();
            $table->unsignedInteger('parent_number')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->unique(['automation_id', 'number']);
        });

        Schema::create('automation_memory_versions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('automation_id')->constrained()->cascadeOnDelete();
            $table->string('repository');
            $table->unsignedInteger('number');
            $table->longText('content');
            $table->string('sha256', 64);
            $table->foreignId('automation_run_id')->nullable()->constrained('automation_runs')->nullOnDelete();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('note')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->unique(['automation_id', 'repository', 'number'], 'automation_memory_versions_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('automation_memory_versions');
        Schema::dropIfExists('automation_versions');
    }
};
