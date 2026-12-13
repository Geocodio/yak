<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('stack_thread_messages') && ! Schema::hasColumn('stack_thread_messages', 'task_run_id')) {
            Schema::table('stack_thread_messages', function (Blueprint $table): void {
                $table->unsignedBigInteger('task_run_id')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('stack_thread_messages', 'task_run_id')) {
            Schema::table('stack_thread_messages', function (Blueprint $table): void {
                $table->dropColumn('task_run_id');
            });
        }
    }
};
