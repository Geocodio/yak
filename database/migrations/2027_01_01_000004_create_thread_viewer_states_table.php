<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The state each person last saw for a thread. A change against this record is what broadcasts and pushes.
     */
    public function up(): void
    {
        Schema::create('thread_viewer_states', function (Blueprint $table) {
            $table->id();
            $table->foreignId('thread_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('state', 24);
            $table->boolean('is_dusty')->default(false);
            $table->timestamp('state_since');
            $table->timestamps();

            $table->unique(['thread_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('thread_viewer_states');
    }
};
