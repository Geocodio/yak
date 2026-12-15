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
        if (! Schema::hasTable('thread_api_requests')) {
            Schema::create('thread_api_requests', function (Blueprint $table): void {
                $table->id();
                $table->string('public_id', 16);
                $table->foreignId('thread_id');
                $table->string('app', 100)->default('default');
                $table->string('name', 200);
                $table->string('created_by', 16);
                $table->foreignId('created_by_user_id')->nullable();
                $table->foreignId('source_request_id')->nullable();
                $table->timestamps();
            });
        }

        $indexColumns = collect(Schema::getIndexes('thread_api_requests'))->map(fn (array $index): array => [$index['unique'], $index['columns']]);
        $foreignKeyColumns = collect(Schema::getForeignKeys('thread_api_requests'))->pluck('columns');

        Schema::table('thread_api_requests', function (Blueprint $table) use ($indexColumns, $foreignKeyColumns): void {
            if (! $indexColumns->contains([true, ['public_id']])) {
                $table->unique('public_id');
            }

            if (! $indexColumns->contains([false, ['thread_id', 'id']])) {
                $table->index(['thread_id', 'id']);
            }

            foreach (['thread_id' => ['threads', 'cascade'], 'created_by_user_id' => ['users', 'null'], 'source_request_id' => ['thread_api_requests', 'null']] as $column => [$parent, $onDelete]) {
                if (! $foreignKeyColumns->contains([$column])) {
                    $foreignKey = $table->foreign($column)->references('id')->on($parent);
                    $onDelete === 'cascade' ? $foreignKey->cascadeOnDelete() : $foreignKey->nullOnDelete();
                }
            }
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('thread_api_requests');
    }
};
