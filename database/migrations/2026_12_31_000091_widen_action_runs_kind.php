<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('action_runs', function (Blueprint $table): void {
            $table->string('kind', 191)->change();
        });
    }

    public function down(): void
    {
        Schema::table('action_runs', function (Blueprint $table): void {
            $table->string('kind', 64)->change();
        });
    }
};
