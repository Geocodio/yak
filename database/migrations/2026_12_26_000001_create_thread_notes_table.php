<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * On MariaDB the table, each foreign key and each index are separate statements, so an attempt that died
     * part-way leaves the table without some of them. Every step is guarded on its own: a rerun creates what is missing.
     */
    public function up(): void
    {
        if (! Schema::hasTable('thread_notes')) {
            Schema::create('thread_notes', function (Blueprint $table) {
                $table->id();
                $table->foreignId('thread_id');
                $table->foreignId('author_user_id')->nullable();
                $table->string('author_name');
                $table->unsignedInteger('number');
                $table->text('body');
                $table->string('surface', 16);
                $table->json('anchor');
                $table->string('state', 16);
                $table->uuid('send_key')->nullable();
                $table->timestamp('sent_at')->nullable();
                $table->timestamp('answered_at')->nullable();
                $table->string('outcome', 16)->nullable();
                $table->text('outcome_summary')->nullable();
                $table->foreignId('outcome_task_run_id')->nullable();
                $table->unsignedBigInteger('event_sequence')->nullable();
                $table->timestamps();
            });
        }

        $indexColumns = collect(Schema::getIndexes('thread_notes'))->map(fn (array $index): array => [$index['unique'], $index['columns']]);
        $foreignKeyColumns = collect(Schema::getForeignKeys('thread_notes'))->pluck('columns');

        Schema::table('thread_notes', function (Blueprint $table) use ($indexColumns, $foreignKeyColumns) {
            if (! $indexColumns->contains([true, ['thread_id', 'number']])) {
                $table->unique(['thread_id', 'number']);
            }

            if (! $indexColumns->contains([false, ['thread_id', 'state']])) {
                $table->index(['thread_id', 'state']);
            }

            if (! $indexColumns->contains([false, ['send_key']])) {
                $table->index('send_key');
            }

            foreach (['thread_id' => ['threads', 'cascade'], 'author_user_id' => ['users', 'null'], 'outcome_task_run_id' => ['task_runs', 'null']] as $column => [$parent, $onDelete]) {
                if (! $foreignKeyColumns->contains([$column])) {
                    $foreignKey = $table->foreign($column)->references('id')->on($parent);
                    $onDelete === 'cascade' ? $foreignKey->cascadeOnDelete() : $foreignKey->nullOnDelete();
                }
            }
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('thread_notes');
    }
};
