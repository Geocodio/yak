<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * @return array<string, array<string, Closure(Blueprint): mixed>>
     */
    private function columns(): array
    {
        return [
            'threads' => [
                'title_source' => fn (Blueprint $table) => $table->string('title_source', 16)->default('first_line'),
                'opens_pull_request' => fn (Blueprint $table) => $table->boolean('opens_pull_request')->default(false),
                'steps' => fn (Blueprint $table) => $table->json('steps')->nullable(),
                'open_questions' => fn (Blueprint $table) => $table->json('open_questions')->nullable(),
                'failure_retries' => fn (Blueprint $table) => $table->unsignedTinyInteger('failure_retries')->default(0),
                'waiting_priority_at' => fn (Blueprint $table) => $table->timestamp('waiting_priority_at')->nullable(),
                'walkthrough_requested_at' => fn (Blueprint $table) => $table->timestamp('walkthrough_requested_at')->nullable(),
                'walkthrough_interruptions' => fn (Blueprint $table) => $table->unsignedTinyInteger('walkthrough_interruptions')->default(0),
                'all_ready_notified_at' => fn (Blueprint $table) => $table->timestamp('all_ready_notified_at')->nullable(),
                'continued_from_thread_id' => fn (Blueprint $table) => $table->foreignId('continued_from_thread_id')->nullable()->constrained('threads')->nullOnDelete(),
                'automation_run_id' => fn (Blueprint $table) => $table->unsignedBigInteger('automation_run_id')->nullable()->index(),
                'close_reason' => fn (Blueprint $table) => $table->string('close_reason', 32)->nullable(),
                'page_revision' => fn (Blueprint $table) => $table->unsignedInteger('page_revision')->default(0),
            ],
            'thread_repositories' => [
                'additions' => fn (Blueprint $table) => $table->unsignedInteger('additions')->nullable(),
                'deletions' => fn (Blueprint $table) => $table->unsignedInteger('deletions')->nullable(),
                'changed_files' => fn (Blueprint $table) => $table->unsignedInteger('changed_files')->nullable(),
                'merge_reason' => fn (Blueprint $table) => $table->string('merge_reason')->nullable(),
                'ci_started_at' => fn (Blueprint $table) => $table->timestamp('ci_started_at')->nullable(),
                'ci_finished_at' => fn (Blueprint $table) => $table->timestamp('ci_finished_at')->nullable(),
            ],
            'repositories' => [
                'is_workspace' => fn (Blueprint $table) => $table->boolean('is_workspace')->default(false),
            ],
            'email_messages' => [
                'forward_fingerprint' => fn (Blueprint $table) => $table->string('forward_fingerprint', 64)->nullable()->index(),
            ],
            'thread_decisions' => [
                'kind' => fn (Blueprint $table) => $table->string('kind', 16)->default('conflict'),
            ],
            'artifacts' => [
                'width' => fn (Blueprint $table) => $table->unsignedSmallInteger('width')->nullable(),
                'height' => fn (Blueprint $table) => $table->unsignedSmallInteger('height')->nullable(),
            ],
            'thread_tool_calls' => [
                'pending_at' => fn (Blueprint $table) => $table->timestamp('pending_at')->nullable(),
            ],
        ];
    }

    public function up(): void
    {
        foreach ($this->columns() as $tableName => $columns) {
            foreach ($columns as $column => $definition) {
                if (! Schema::hasTable($tableName) || Schema::hasColumn($tableName, $column)) {
                    continue;
                }

                Schema::table($tableName, fn (Blueprint $table) => $definition($table));

                // Renames before this column existed cannot be told from typed titles, so no old title is ever replaced.
                if ($column === 'title_source') {
                    DB::table('threads')->update(['title_source' => 'typed']);
                }
            }
        }
    }

    public function down(): void
    {
        foreach ($this->columns() as $tableName => $columns) {
            foreach (array_keys($columns) as $column) {
                // The close reason, the follow-up link and the merge reason belong to earlier work.
                if (in_array($column, ['close_reason', 'continued_from_thread_id', 'merge_reason'], true) || ! Schema::hasColumn($tableName, $column)) {
                    continue;
                }

                if ($column === 'automation_run_id' || $column === 'forward_fingerprint') {
                    Schema::table($tableName, fn (Blueprint $table) => $table->dropIndex([$column]));
                }

                Schema::table($tableName, fn (Blueprint $table) => $table->dropColumn($column));
            }
        }
    }
};
