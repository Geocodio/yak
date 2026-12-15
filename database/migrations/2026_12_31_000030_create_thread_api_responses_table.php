<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * On MariaDB the table, each foreign key and each index are separate statements, so an attempt that died
     * part-way leaves the table without some of them. Every step is guarded on its own: a rerun creates what is missing.
     *
     * The request body is at most 1 MB, so it is a mediumText (16 MB). A response body is cut at 1 MB and its headers
     * can pass 64 KB, which a text column cannot hold.
     */
    public function up(): void
    {
        if (! Schema::hasTable('thread_api_responses')) {
            Schema::create('thread_api_responses', function (Blueprint $table): void {
                $table->id();
                $table->string('public_id', 16);
                $table->foreignId('thread_id');
                $table->foreignId('thread_api_request_id');
                $table->uuid('client_key');
                $table->string('sent_by', 16);
                $table->foreignId('sent_by_user_id')->nullable();
                $table->foreignId('task_run_id')->nullable();
                $table->string('method', 16);
                $table->string('path', 2048);
                $table->json('parameters')->nullable();
                $table->json('headers')->nullable();
                $table->mediumText('body')->nullable();
                $table->string('key_label', 100)->nullable();
                $table->unsignedSmallInteger('expected_status')->nullable();
                $table->string('state', 16)->default('waiting');
                $table->unsignedSmallInteger('status')->nullable();
                $table->mediumText('response_headers')->nullable();
                $table->longText('response_body')->nullable();
                $table->unsignedInteger('body_bytes')->default(0);
                $table->unsignedInteger('cut_bytes')->default(0);
                $table->boolean('is_body_cut')->default(false);
                $table->string('content_type', 255)->nullable();
                $table->unsignedInteger('duration_ms')->nullable();
                $table->text('error')->nullable();
                $table->char('code_fingerprint', 64)->nullable();
                $table->json('shown_paths')->nullable();
                $table->timestamp('sent_at')->nullable();
                $table->timestamp('finished_at')->nullable();
                $table->timestamps();
            });
        }

        $indexColumns = collect(Schema::getIndexes('thread_api_responses'))->map(fn (array $index): array => [$index['unique'], $index['columns']]);
        $foreignKeyColumns = collect(Schema::getForeignKeys('thread_api_responses'))->pluck('columns');

        Schema::table('thread_api_responses', function (Blueprint $table) use ($indexColumns, $foreignKeyColumns): void {
            if (! $indexColumns->contains([true, ['public_id']])) {
                $table->unique('public_id');
            }

            if (! $indexColumns->contains([true, ['thread_id', 'client_key']])) {
                $table->unique(['thread_id', 'client_key']);
            }

            if (! $indexColumns->contains([false, ['thread_api_request_id', 'id']])) {
                $table->index(['thread_api_request_id', 'id']);
            }

            if (! $indexColumns->contains([false, ['thread_id', 'state', 'id']])) {
                $table->index(['thread_id', 'state', 'id']);
            }

            if (! $indexColumns->contains([false, ['state', 'created_at']])) {
                $table->index(['state', 'created_at']);
            }

            foreach (['thread_id' => ['threads', 'cascade'], 'thread_api_request_id' => ['thread_api_requests', 'cascade'], 'sent_by_user_id' => ['users', 'null'], 'task_run_id' => ['task_runs', 'null']] as $column => [$parent, $onDelete]) {
                if (! $foreignKeyColumns->contains([$column])) {
                    $foreignKey = $table->foreign($column)->references('id')->on($parent);
                    $onDelete === 'cascade' ? $foreignKey->cascadeOnDelete() : $foreignKey->nullOnDelete();
                }
            }
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('thread_api_responses');
    }
};
