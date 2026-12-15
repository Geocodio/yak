<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('task_runs', function (Blueprint $table): void {
            // The turn's thread started in a sandbox warmed while the person typed.
            $table->boolean('warm_sandbox_adopted')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('task_runs', function (Blueprint $table): void {
            $table->dropColumn('warm_sandbox_adopted');
        });
    }
};
