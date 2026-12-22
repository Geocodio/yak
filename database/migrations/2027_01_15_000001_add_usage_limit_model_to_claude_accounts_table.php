<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('claude_accounts', function (Blueprint $table): void {
            $table->string('usage_limit_model')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('claude_accounts', function (Blueprint $table): void {
            $table->dropColumn('usage_limit_model');
        });
    }
};
