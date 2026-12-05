<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The column and its foreign key are separate statements on MariaDB, so each is guarded on its own.
        if (! Schema::hasColumn('task_runs', 'stopped_by_user_id')) {
            Schema::table('task_runs', function (Blueprint $table) {
                $table->foreignId('stopped_by_user_id')->nullable()->after('driver_user_id');
            });
        }

        if (! collect(Schema::getForeignKeys('task_runs'))->pluck('columns')->contains(['stopped_by_user_id'])) {
            Schema::table('task_runs', function (Blueprint $table) {
                $table->foreign('stopped_by_user_id')->references('id')->on('users')->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        Schema::table('task_runs', function (Blueprint $table) {
            $table->dropConstrainedForeignId('stopped_by_user_id');
        });
    }
};
