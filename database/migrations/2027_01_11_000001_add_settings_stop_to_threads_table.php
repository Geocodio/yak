<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('threads', function (Blueprint $table) {
            // The default branch's project settings file the baseline hashes; null when it has none.
            $table->longText('settings_baseline_content')->nullable();
            // A change a person accepted for this session: {project, content}. A fresh session drops it.
            $table->json('settings_accepted')->nullable();
            // What the settings check saw when it stopped the thread: the file, its content and the step that changed it.
            $table->json('settings_stop')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('threads', function (Blueprint $table) {
            $table->dropColumn(['settings_baseline_content', 'settings_accepted', 'settings_stop']);
        });
    }
};
