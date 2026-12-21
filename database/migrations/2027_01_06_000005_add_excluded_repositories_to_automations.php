<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The repositories that a built-in automation leaves out. A built-in works in every repository until an admin leaves
 * one out, so a new repository is on without anybody saying so. Additive only: the previous release ignores it.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('automations', 'excluded_repository_ids')) {
            Schema::table('automations', function (Blueprint $table): void {
                $table->json('excluded_repository_ids')->nullable();
            });
        }
    }
};
