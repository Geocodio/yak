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
            $table->index(['thread_id', 'turn_state']);
        });
    }

    public function down(): void
    {
        Schema::table('task_runs', function (Blueprint $table) {
            // MariaDB drops the index of the foreign key once another one covers it, so the key gets its own back first.
            if (! Schema::hasIndex('task_runs', ['thread_id'])) {
                $table->index('thread_id', 'task_runs_thread_id_foreign');
            }
            $table->dropIndex(['thread_id', 'turn_state']);
        });
        Schema::table('thread_events', function (Blueprint $table) {
            $table->dropIndex(['thread_id', 'type', 'sequence']);
        });
    }
};
