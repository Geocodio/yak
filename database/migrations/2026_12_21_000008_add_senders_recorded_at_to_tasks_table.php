<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * `tasks.senders_recorded_at` marks a flushed follow-up whose folded senders were written to `drained_send_keys`.
     */
    public function up(): void
    {
        if (! Schema::hasColumn('tasks', 'senders_recorded_at')) {
            Schema::table('tasks', function (Blueprint $table) {
                $table->timestamp('senders_recorded_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('tasks', 'senders_recorded_at')) {
            Schema::table('tasks', function (Blueprint $table) {
                $table->dropColumn('senders_recorded_at');
            });
        }
    }
};
