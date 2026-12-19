<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The columns of automations v2 on existing tables. Additive only: the previous release ignores them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('automations', function (Blueprint $table): void {
            $table->string('built_in')->nullable()->unique();
            $table->string('repository_mode', 8)->default('one');
            $table->json('repositories')->nullable();
            $table->json('repository_notes')->nullable();
            $table->json('guardrails')->nullable();
            $table->json('outcomes')->nullable();
            $table->string('start_mode', 16)->default('draft');
            $table->json('steps')->nullable();
            $table->json('event_trigger')->nullable();
            $table->json('proposal')->nullable();
            $table->unsignedBigInteger('current_version_id')->nullable();
            $table->unsignedBigInteger('consented_version_id')->nullable();
            $table->timestamp('last_attended_at')->nullable();
        });

        Schema::table('automation_runs', function (Blueprint $table): void {
            $table->string('repository')->nullable();
            $table->unsignedBigInteger('automation_version_id')->nullable();
            $table->unsignedBigInteger('memory_version_seen_id')->nullable();
            $table->unsignedBigInteger('memory_version_saved_id')->nullable();
            $table->string('memory_note')->nullable();
            $table->timestamp('asked_at')->nullable();
            $table->unsignedBigInteger('origin_automation_id')->nullable();
            $table->unsignedSmallInteger('trigger_depth')->default(0);
            $table->index(['automation_id', 'repository']);
        });

        Schema::table('threads', function (Blueprint $table): void {
            $table->unsignedBigInteger('started_by_run_id')->nullable()->index();
            $table->string('automation_key')->nullable();
            $table->boolean('is_automation_setup')->default(false);
        });

        Schema::table('task_runs', function (Blueprint $table): void {
            $table->unsignedBigInteger('automation_run_id')->nullable()->index();
        });

        Schema::table('connection_calls', function (Blueprint $table): void {
            $table->unsignedBigInteger('automation_run_id')->nullable()->index();
        });

        Schema::table('repositories', function (Blueprint $table): void {
            $table->unsignedInteger('automation_pr_budget')->default(5);
        });
    }

    public function down(): void
    {
        Schema::table('repositories', fn (Blueprint $table) => $table->dropColumn('automation_pr_budget'));
        Schema::table('connection_calls', function (Blueprint $table): void {
            $table->dropIndex(['automation_run_id']);
            $table->dropColumn('automation_run_id');
        });
        Schema::table('task_runs', function (Blueprint $table): void {
            $table->dropIndex(['automation_run_id']);
            $table->dropColumn('automation_run_id');
        });
        Schema::table('threads', function (Blueprint $table): void {
            $table->dropIndex(['started_by_run_id']);
            $table->dropColumn(['started_by_run_id', 'automation_key', 'is_automation_setup']);
        });
        Schema::table('automation_runs', function (Blueprint $table): void {
            $table->dropIndex(['automation_id', 'repository']);
            $table->dropColumn(['repository', 'automation_version_id', 'memory_version_seen_id', 'memory_version_saved_id', 'memory_note', 'asked_at', 'origin_automation_id', 'trigger_depth']);
        });
        Schema::table('automations', function (Blueprint $table): void {
            $table->dropUnique(['built_in']);
            $table->dropColumn(['built_in', 'repository_mode', 'repositories', 'repository_notes', 'guardrails', 'outcomes', 'start_mode', 'steps', 'event_trigger', 'proposal', 'current_version_id', 'consented_version_id', 'last_attended_at']);
        });
    }
};
