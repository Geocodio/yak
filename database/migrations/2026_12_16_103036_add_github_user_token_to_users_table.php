<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->text('github_access_token')->nullable();
            $table->text('github_refresh_token')->nullable();
            $table->timestamp('github_access_token_expires_at')->nullable();
            $table->timestamp('github_refresh_token_expires_at')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['github_access_token', 'github_refresh_token', 'github_access_token_expires_at', 'github_refresh_token_expires_at']);
        });
    }
};
