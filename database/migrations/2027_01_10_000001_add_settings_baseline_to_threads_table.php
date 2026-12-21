<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('threads', function (Blueprint $table) {
            // The sha256 of the project settings file at the commit the checkout started from, fetched from GitHub, or 'absent'.
            $table->json('settings_baseline')->nullable();
            $table->string('settings_baseline_commit', 64)->nullable();
            // When a runner saw a settings file differ from that baseline; the thread stays stopped.
            $table->timestamp('settings_changed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('threads', function (Blueprint $table) {
            $table->dropColumn(['settings_baseline', 'settings_baseline_commit', 'settings_changed_at']);
        });
    }
};
