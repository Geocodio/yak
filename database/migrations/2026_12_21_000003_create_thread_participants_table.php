<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('thread_participants')) {
            return;
        }

        Schema::create('thread_participants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('thread_id')->constrained('threads')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->unsignedSmallInteger('position');
            $table->timestamp('first_acted_at');
            $table->timestamps();

            $table->unique(['thread_id', 'user_id']);
            $table->unique(['thread_id', 'position']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('thread_participants');
    }
};
