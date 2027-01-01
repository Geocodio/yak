<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Prompts and agent reports have no size bound, and a text column holds only 64 KB. */
    public function up(): void
    {
        Schema::table('threads', function (Blueprint $table) {
            $table->longText('append_system_prompt')->nullable()->change();
        });

        Schema::table('task_runs', function (Blueprint $table) {
            $table->longText('prompt')->nullable()->change();
        });

        Schema::table('tasks', function (Blueprint $table) {
            $table->longText('result_summary')->nullable()->change();
            $table->longText('pr_body_update')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('threads', function (Blueprint $table) {
            $table->text('append_system_prompt')->nullable()->change();
        });

        Schema::table('task_runs', function (Blueprint $table) {
            $table->text('prompt')->nullable()->change();
        });

        Schema::table('tasks', function (Blueprint $table) {
            $table->text('result_summary')->nullable()->change();
            $table->text('pr_body_update')->nullable()->change();
        });
    }
};
