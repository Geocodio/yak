<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The repositories whose text a thread family holds without using them. Who cannot open one does not see the family.
        Schema::create('thread_repository_reads', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('root_thread_id')->constrained('threads')->cascadeOnDelete();
            $table->string('repo');
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['root_thread_id', 'repo']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('thread_repository_reads');
    }
};
