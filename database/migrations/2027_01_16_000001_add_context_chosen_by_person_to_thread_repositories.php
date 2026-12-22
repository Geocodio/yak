<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('thread_repositories', function (Blueprint $table) {
            $table->boolean('is_context_by_person')->default(false)->after('role');
        });

        // A repository that was context from the start is a person's choice, except in a research thread, where every one is.
        DB::table('thread_repositories')
            ->where('role', 'context')
            ->where('added_by', 'start')
            ->whereNotExists(fn (Builder $query) => $query->from('tasks')->whereColumn('tasks.thread_id', 'thread_repositories.thread_id')->whereNull('tasks.parent_task_id')->where('tasks.mode', 'research'))
            ->update(['is_context_by_person' => true]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('thread_repositories', function (Blueprint $table) {
            $table->dropColumn('is_context_by_person');
        });
    }
};
