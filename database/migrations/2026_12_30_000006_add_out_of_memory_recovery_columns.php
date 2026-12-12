<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('task_runs', function (Blueprint $table) {
            $table->json('oom_events')->nullable();
            $table->json('runner_errors')->nullable();
            $table->json('runner_failure')->nullable();
        });

        Schema::table('threads', function (Blueprint $table) {
            $table->unsignedInteger('sandbox_oom_kills_seen')->default(0);
            $table->boolean('needs_sandbox_restart')->default(false);
            $table->json('oom_restart')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('task_runs', function (Blueprint $table) {
            $table->dropColumn(['oom_events', 'runner_errors', 'runner_failure']);
        });

        Schema::table('threads', function (Blueprint $table) {
            $table->dropColumn(['sandbox_oom_kills_seen', 'needs_sandbox_restart', 'oom_restart']);
        });
    }
};
