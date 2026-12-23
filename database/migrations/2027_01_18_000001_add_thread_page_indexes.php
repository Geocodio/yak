<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** The thread page asks for a few event types of one thread, and for the turn that has not ended. */
    public function up(): void
    {
        Schema::table('thread_events', function (Blueprint $table) {
            $table->index(['thread_id', 'type', 'sequence']);
        });
        Schema::table('task_runs', function (Blueprint $table) {
            // With thread_id first, MariaDB uses it for the foreign key, and every change of turn_state then locks the thread.
            $table->index(['turn_state', 'thread_id']);
        });
    }

    public function down(): void
    {
        Schema::table('task_runs', function (Blueprint $table) {
            $table->dropIndex(['turn_state', 'thread_id']);
        });
        Schema::table('thread_events', function (Blueprint $table) {
            $table->dropIndex(['thread_id', 'type', 'sequence']);
        });
    }
};
