<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('threads', 'queue_paused_reason')) {
            Schema::table('threads', function (Blueprint $table) {
                $table->string('queue_paused_reason', 16)->nullable();
            });
        }

        // The column and its foreign key are separate statements on MariaDB, so each is guarded on its own.
        if (! Schema::hasColumn('threads', 'queue_paused_by_user_id')) {
            Schema::table('threads', function (Blueprint $table) {
                $table->foreignId('queue_paused_by_user_id')->nullable();
            });
        }

        if (! collect(Schema::getForeignKeys('threads'))->pluck('columns')->contains(['queue_paused_by_user_id'])) {
            Schema::table('threads', function (Blueprint $table) {
                $table->foreign('queue_paused_by_user_id')->references('id')->on('users')->nullOnDelete();
            });
        }

        if (! Schema::hasColumn('threads', 'queue_paused_at')) {
            Schema::table('threads', function (Blueprint $table) {
                $table->timestamp('queue_paused_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (collect(Schema::getForeignKeys('threads'))->pluck('columns')->contains(['queue_paused_by_user_id'])) {
            Schema::table('threads', function (Blueprint $table) {
                $table->dropForeign(['queue_paused_by_user_id']);
            });
        }

        foreach (['queue_paused_at', 'queue_paused_by_user_id', 'queue_paused_reason'] as $column) {
            if (Schema::hasColumn('threads', $column)) {
                Schema::table('threads', function (Blueprint $table) use ($column) {
                    $table->dropColumn($column);
                });
            }
        }
    }
};
