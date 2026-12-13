<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `connection_id` is the connection a reading came from, also after that connection is gone, so it has no foreign key.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('automation_runs') && ! Schema::hasColumn('automation_runs', 'connection_id')) {
            Schema::table('automation_runs', function (Blueprint $table): void {
                $table->unsignedBigInteger('connection_id')->nullable();
                $table->string('check_key', 40)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('automation_runs', 'connection_id')) {
            Schema::table('automation_runs', function (Blueprint $table): void {
                $table->dropColumn(['connection_id', 'check_key']);
            });
        }
    }
};
