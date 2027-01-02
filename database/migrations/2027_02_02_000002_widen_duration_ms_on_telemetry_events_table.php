<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** A pull request can stay open longer than the 49.7 days of milliseconds that an unsigned integer holds. */
    public function up(): void
    {
        Schema::table('telemetry_events', function (Blueprint $table) {
            $table->unsignedBigInteger('duration_ms')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('telemetry_events', function (Blueprint $table) {
            $table->unsignedInteger('duration_ms')->nullable()->change();
        });
    }
};
