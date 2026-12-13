<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A removed connection keeps its row, so the threads that read it keep its rules. Its name is free for a new one, which
 * the form checks, so the name has no unique index.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('connections')) {
            return;
        }

        if (! Schema::hasColumn('connections', 'deleted_at')) {
            Schema::table('connections', function (Blueprint $table): void {
                $table->softDeletes();
            });
        }

        if (Schema::hasIndex('connections', ['name'], 'unique')) {
            Schema::table('connections', function (Blueprint $table): void {
                $table->dropUnique(['name']);
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasColumn('connections', 'deleted_at')) {
            return;
        }

        DB::table('connections')->whereNotNull('deleted_at')->delete();

        Schema::table('connections', function (Blueprint $table): void {
            $table->dropSoftDeletes();
        });

        if (! Schema::hasIndex('connections', ['name'], 'unique')) {
            Schema::table('connections', function (Blueprint $table): void {
                $table->unique('name');
            });
        }
    }
};
