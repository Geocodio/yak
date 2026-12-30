<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dataset_updates', function (Blueprint $table): void {
            $table->longText('login_values')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('dataset_updates', function (Blueprint $table): void {
            $table->dropColumn('login_values');
        });
    }
};
