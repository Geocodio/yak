<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('threads', function (Blueprint $table) {
            // The sha256 of each Claude settings file of the sandbox before any agent ran, or 'absent'.
            $table->json('settings_baseline')->nullable();
            // When a runner saw a settings file differ from that baseline; the thread stays stopped.
            $table->timestamp('settings_changed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('threads', function (Blueprint $table) {
            $table->dropColumn(['settings_baseline', 'settings_changed_at']);
        });
    }
};
