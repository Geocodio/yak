<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('claude_accounts', function (Blueprint $table): void {
            $table->unsignedSmallInteger('max_concurrent_deep_reviews')->default(2);
        });
    }

    public function down(): void
    {
        Schema::table('claude_accounts', function (Blueprint $table): void {
            $table->dropColumn('max_concurrent_deep_reviews');
        });
    }
};
