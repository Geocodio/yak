<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Each column is guarded, so a run that stopped halfway can run again. `tasks.senders_recorded_at` marks a
     * flushed follow-up whose folded senders were written to `drained_send_keys`.
     */
    public function up(): void
    {
        if (! Schema::hasColumn('drained_send_keys', 'author_name')) {
            Schema::table('drained_send_keys', function (Blueprint $table) {
                $table->string('author_name')->nullable()->after('author_user_id');
            });
        }

        if (! Schema::hasColumn('drained_send_keys', 'source')) {
            Schema::table('drained_send_keys', function (Blueprint $table) {
                $table->string('source')->nullable()->after('author_name');
            });
        }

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

        foreach (['source', 'author_name'] as $column) {
            if (Schema::hasColumn('drained_send_keys', $column)) {
                Schema::table('drained_send_keys', function (Blueprint $table) use ($column) {
                    $table->dropColumn($column);
                });
            }
        }
    }
};
