<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * On MariaDB the columns and the foreign key are separate statements, so an attempt that died part-way leaves some
     * of them. Each is checked on its own: a rerun adds what is missing, and a rollback drops what is there.
     */
    public function up(): void
    {
        if (! Schema::hasColumn('thread_decisions', 'withdrawn_by_user_id')) {
            Schema::table('thread_decisions', function (Blueprint $table) {
                $table->unsignedBigInteger('withdrawn_by_user_id')->nullable()->after('picked_at');
            });
        }

        if (! Schema::hasColumn('thread_decisions', 'withdrawn_at')) {
            Schema::table('thread_decisions', function (Blueprint $table) {
                $table->timestamp('withdrawn_at')->nullable()->after('withdrawn_by_user_id');
            });
        }

        if (! $this->hasWithdrawnForeignKey()) {
            Schema::table('thread_decisions', function (Blueprint $table) {
                $table->foreign('withdrawn_by_user_id')->references('id')->on('users')->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        if ($this->hasWithdrawnForeignKey()) {
            Schema::table('thread_decisions', function (Blueprint $table) {
                $table->dropForeign(['withdrawn_by_user_id']);
            });
        }

        foreach (['withdrawn_by_user_id', 'withdrawn_at'] as $column) {
            if (Schema::hasColumn('thread_decisions', $column)) {
                Schema::table('thread_decisions', function (Blueprint $table) use ($column) {
                    $table->dropColumn($column);
                });
            }
        }
    }

    private function hasWithdrawnForeignKey(): bool
    {
        return collect(Schema::getForeignKeys('thread_decisions'))->pluck('columns')->contains(['withdrawn_by_user_id']);
    }
};
