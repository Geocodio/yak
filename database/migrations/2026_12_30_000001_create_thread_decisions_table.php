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
        if (! Schema::hasTable('thread_decisions')) {
            Schema::create('thread_decisions', function (Blueprint $table) {
                $table->id();
                $table->foreignId('thread_id');
                $table->foreignId('raised_by_user_id')->nullable();
                $table->string('raised_by_name')->nullable();
                $table->foreignId('task_run_id')->nullable();
                $table->foreignId('first_task_run_id')->nullable();
                $table->foreignId('first_user_id')->nullable();
                $table->string('first_name');
                $table->text('first_text');
                $table->boolean('first_is_done')->default(false);
                $table->foreignId('second_user_id')->nullable();
                $table->string('second_name');
                $table->string('second_source', 32)->nullable();
                $table->text('second_text');
                $table->foreignId('pending_steering_message_id')->nullable();
                $table->string('reason', 500);
                $table->string('output_kind', 16);
                $table->foreignId('artifact_id')->nullable();
                $table->unsignedInteger('artifact_version')->nullable();
                $table->string('state', 16);
                $table->string('choice', 16)->nullable();
                $table->foreignId('decided_by_user_id')->nullable();
                $table->timestamp('decided_at')->nullable();
                $table->json('preferences')->nullable();
                $table->string('pick', 8)->nullable();
                $table->text('mix_text')->nullable();
                $table->foreignId('picked_by_user_id')->nullable();
                $table->timestamp('picked_at')->nullable();
                $table->unsignedBigInteger('event_sequence')->nullable();
                $table->timestamps();
            });
        }

        $indexColumns = collect(Schema::getIndexes('thread_decisions'))->map(fn (array $index): array => [$index['unique'], $index['columns']]);
        $foreignKeyColumns = collect(Schema::getForeignKeys('thread_decisions'))->pluck('columns');

        Schema::table('thread_decisions', function (Blueprint $table) use ($indexColumns, $foreignKeyColumns) {
            if (! $indexColumns->contains([false, ['thread_id', 'state']])) {
                $table->index(['thread_id', 'state']);
            }

            $keys = [
                'thread_id' => ['threads', 'cascade'],
                'raised_by_user_id' => ['users', 'null'],
                'task_run_id' => ['task_runs', 'null'],
                'first_task_run_id' => ['task_runs', 'null'],
                'first_user_id' => ['users', 'null'],
                'second_user_id' => ['users', 'null'],
                'pending_steering_message_id' => ['pending_steering_messages', 'null'],
                'artifact_id' => ['artifacts', 'null'],
                'decided_by_user_id' => ['users', 'null'],
                'picked_by_user_id' => ['users', 'null'],
            ];

            foreach ($keys as $column => [$parent, $onDelete]) {
                if (! $foreignKeyColumns->contains([$column])) {
                    $foreignKey = $table->foreign($column)->references('id')->on($parent);
                    $onDelete === 'cascade' ? $foreignKey->cascadeOnDelete() : $foreignKey->nullOnDelete();
                }
            }
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('thread_decisions');
    }
};
