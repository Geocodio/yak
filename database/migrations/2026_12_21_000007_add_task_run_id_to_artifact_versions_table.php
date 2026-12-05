<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The run that saved a shared file: on the file for its first version, on each later version for that one.
     * Rows from before stay null, and the page shows no "asked by" for them.
     */
    public function up(): void
    {
        foreach (['artifacts', 'artifact_versions'] as $tableName) {
            if (! Schema::hasColumn($tableName, 'task_run_id')) {
                Schema::table($tableName, function (Blueprint $table): void {
                    $table->foreignId('task_run_id')->nullable()->constrained('task_runs')->nullOnDelete();
                });
            }
        }
    }

    public function down(): void
    {
        foreach (['artifacts', 'artifact_versions'] as $tableName) {
            if (Schema::hasColumn($tableName, 'task_run_id')) {
                Schema::table($tableName, function (Blueprint $table): void {
                    $table->dropConstrainedForeignId('task_run_id');
                });
            }
        }
    }
};
