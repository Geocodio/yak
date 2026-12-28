<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Who could open a shell in a thread's sandbox. A deleted person keeps their row with a null user, so their shell
     * still counts. Rows with a null user never collide in the unique index.
     *
     * Every step is guarded on its own, so a rerun after a cut-off run creates what is missing.
     */
    public function up(): void
    {
        if (! Schema::hasTable('thread_shell_users')) {
            Schema::create('thread_shell_users', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('thread_id');
                $table->unsignedBigInteger('user_id')->nullable();
                $table->timestamps();
            });
        }

        $foreignKeyColumns = collect(Schema::getForeignKeys('thread_shell_users'))->pluck('columns');

        Schema::table('thread_shell_users', function (Blueprint $table) use ($foreignKeyColumns): void {
            if (! Schema::hasIndex('thread_shell_users', ['thread_id', 'user_id'], 'unique')) {
                $table->unique(['thread_id', 'user_id']);
            }

            if (! $foreignKeyColumns->contains(['thread_id'])) {
                $table->foreign('thread_id')->references('id')->on('threads')->cascadeOnDelete();
            }

            if (! $foreignKeyColumns->contains(['user_id'])) {
                $table->foreign('user_id')->references('id')->on('users')->nullOnDelete();
            }
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('thread_shell_users');
    }
};
