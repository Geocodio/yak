<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('threads', function (Blueprint $table) {
            // The generation of the runner that said it holds steps and checks the settings. Any other live runner is replaced.
            $table->unsignedInteger('runner_holds_generation')->nullable();
            // The git blob ids of the default branch's skill, command and agent files; null until they are read.
            $table->json('settings_baseline_skills')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('threads', function (Blueprint $table) {
            $table->dropColumn(['runner_holds_generation', 'settings_baseline_skills']);
        });
    }
};
