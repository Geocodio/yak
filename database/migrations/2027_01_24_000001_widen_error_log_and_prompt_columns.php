<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** A prompt can carry a whole CI output, a system prompt two AGENTS.md files, and the error of a failed query repeats its values: each can pass the 64 KB of a text column. */
    public function up(): void
    {
        Schema::table('tasks', function (Blueprint $table) {
            $table->longText('error_log')->nullable()->change();
        });

        Schema::table('task_runs', function (Blueprint $table) {
            $table->longText('prompt')->nullable()->change();
        });

        Schema::table('threads', function (Blueprint $table) {
            $table->longText('append_system_prompt')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('tasks', function (Blueprint $table) {
            $table->text('error_log')->nullable()->change();
        });

        Schema::table('task_runs', function (Blueprint $table) {
            $table->text('prompt')->nullable()->change();
        });

        Schema::table('threads', function (Blueprint $table) {
            $table->text('append_system_prompt')->nullable()->change();
        });
    }
};
