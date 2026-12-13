<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('automation_runs') && ! Schema::hasColumn('automation_runs', 'after_turn_id')) {
            Schema::table('automation_runs', function (Blueprint $table): void {
                $table->unsignedBigInteger('after_turn_id')->default(0);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('automation_runs', 'after_turn_id')) {
            Schema::table('automation_runs', function (Blueprint $table): void {
                $table->dropColumn('after_turn_id');
            });
        }
    }
};
