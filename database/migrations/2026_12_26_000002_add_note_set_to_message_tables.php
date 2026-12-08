<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const array TABLES = ['pending_steering_messages', 'thread_turn_messages'];

    public function up(): void
    {
        foreach (self::TABLES as $table) {
            if (! Schema::hasColumn($table, 'note_set')) {
                Schema::table($table, function (Blueprint $blueprint) {
                    $blueprint->json('note_set')->nullable();
                });
            }
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $table) {
            if (Schema::hasColumn($table, 'note_set')) {
                Schema::table($table, function (Blueprint $blueprint) {
                    $blueprint->dropColumn('note_set');
                });
            }
        }
    }
};
