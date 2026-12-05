<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * On MariaDB the table, each foreign key and each unique index are separate statements, so an attempt that died
     * part-way leaves the table without some of them. Every step is guarded on its own: a rerun creates what is missing.
     */
    public function up(): void
    {
        if (! Schema::hasTable('thread_participants')) {
            Schema::create('thread_participants', function (Blueprint $table) {
                $table->id();
                $table->foreignId('thread_id');
                $table->foreignId('user_id');
                $table->unsignedSmallInteger('position');
                $table->timestamp('first_acted_at');
                $table->timestamps();
            });
        }

        $uniqueIndexes = collect(Schema::getIndexes('thread_participants'))->where('unique', true)->pluck('columns');
        $foreignKeyColumns = collect(Schema::getForeignKeys('thread_participants'))->pluck('columns');

        Schema::table('thread_participants', function (Blueprint $table) use ($uniqueIndexes, $foreignKeyColumns) {
            foreach ([['thread_id', 'user_id'], ['thread_id', 'position']] as $columns) {
                if (! $uniqueIndexes->contains($columns)) {
                    $table->unique($columns);
                }
            }

            foreach (['thread_id' => 'threads', 'user_id' => 'users'] as $column => $parent) {
                if (! $foreignKeyColumns->contains([$column])) {
                    $table->foreign($column)->references('id')->on($parent)->cascadeOnDelete();
                }
            }
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('thread_participants');
    }
};
