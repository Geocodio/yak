<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['automation_runs', 'automation_events'] as $table) {
            Schema::table($table, function (Blueprint $table): void {
                $table->json('origin_chain')->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (['automation_runs', 'automation_events'] as $table) {
            Schema::table($table, function (Blueprint $table): void {
                $table->dropColumn('origin_chain');
            });
        }
    }
};
