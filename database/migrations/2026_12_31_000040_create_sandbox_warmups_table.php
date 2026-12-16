<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sandbox_warmups', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('repository_id')->constrained()->cascadeOnDelete();
            $table->string('container')->unique();
            $table->string('state', 20);
            // The template the container was copied from; a thread only adopts a copy of the current one.
            $table->string('template_source')->nullable();
            $table->boolean('is_limited');
            // Each open composer that holds the sandbox, with when its share ends; the lease is the latest of them.
            $table->json('holders')->nullable();
            $table->timestamp('lease_expires_at');
            // The thread that claimed the sandbox when it started; its first turn adopts it.
            $table->unsignedBigInteger('thread_id')->nullable()->index();
            $table->timestamps();

            $table->index(['user_id', 'thread_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sandbox_warmups');
    }
};
