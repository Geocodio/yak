<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Each column is guarded, so a run that stopped halfway can run again.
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
    }

    public function down(): void
    {
        foreach (['source', 'author_name'] as $column) {
            if (Schema::hasColumn('drained_send_keys', $column)) {
                Schema::table('drained_send_keys', function (Blueprint $table) use ($column) {
                    $table->dropColumn($column);
                });
            }
        }
    }
};
