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
        if (! Schema::hasTable('thread_comments')) {
            Schema::create('thread_comments', function (Blueprint $table) {
                $table->id();
                $table->foreignId('thread_id');
                $table->foreignId('author_user_id')->nullable();
                $table->string('author_name');
                $table->text('body');
                $table->json('mentions');
                $table->uuid('send_key')->nullable();
                $table->unsignedBigInteger('event_sequence')->nullable();
                $table->foreignId('delivered_task_run_id')->nullable();
                $table->timestamps();
            });
        }

        $indexColumns = collect(Schema::getIndexes('thread_comments'))->map(fn (array $index): array => [$index['unique'], $index['columns']]);
        $foreignKeyColumns = collect(Schema::getForeignKeys('thread_comments'))->pluck('columns');

        Schema::table('thread_comments', function (Blueprint $table) use ($indexColumns, $foreignKeyColumns) {
            if (! $indexColumns->contains([true, ['thread_id', 'send_key']])) {
                $table->unique(['thread_id', 'send_key']);
            }

            if (! $indexColumns->contains([false, ['thread_id', 'delivered_task_run_id']])) {
                $table->index(['thread_id', 'delivered_task_run_id']);
            }

            foreach (['thread_id' => ['threads', 'cascade'], 'author_user_id' => ['users', 'null'], 'delivered_task_run_id' => ['task_runs', 'null']] as $column => [$parent, $onDelete]) {
                if (! $foreignKeyColumns->contains([$column])) {
                    $foreignKey = $table->foreign($column)->references('id')->on($parent);
                    $onDelete === 'cascade' ? $foreignKey->cascadeOnDelete() : $foreignKey->nullOnDelete();
                }
            }
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('thread_comments');
    }
};
