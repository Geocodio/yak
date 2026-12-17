<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Merges a person asked Yak to make once the checks of a pull request pass, pinned to one commit.
     */
    public function up(): void
    {
        Schema::create('armed_merges', function (Blueprint $table) {
            $table->id();
            $table->foreignId('thread_id')->constrained()->cascadeOnDelete();
            $table->foreignId('thread_repository_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('source', 16);
            $table->string('head_sha', 64)->nullable();
            $table->string('waits_for_push_from', 64)->nullable();
            $table->string('method', 16)->nullable();
            $table->string('state', 16);
            $table->string('reason', 32)->nullable();
            $table->json('detail')->nullable();
            $table->timestamp('armed_at');
            $table->timestamp('checked_at')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->foreignId('resolved_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['state', 'checked_at']);
            $table->index(['thread_repository_id', 'state']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('armed_merges');
    }
};
