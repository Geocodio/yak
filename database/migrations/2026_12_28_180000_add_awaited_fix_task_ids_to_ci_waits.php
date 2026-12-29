<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['thread_repositories', 'tasks'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->json('awaited_fix_task_ids')->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (['thread_repositories', 'tasks'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropColumn('awaited_fix_task_ids');
            });
        }
    }
};
