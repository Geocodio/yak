<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('automations', 'resumed_at')) {
            Schema::table('automations', function (Blueprint $table): void {
                $table->timestamp('resumed_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('automations', 'resumed_at')) {
            Schema::table('automations', function (Blueprint $table): void {
                $table->dropColumn('resumed_at');
            });
        }
    }
};
