<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('threads', function (Blueprint $table) {
            $table->text('unpushed_commits_error')->nullable();
            $table->unsignedTinyInteger('unpushed_commits_attempts')->default(0);
            $table->timestamp('unpushed_commits_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('threads', function (Blueprint $table) {
            $table->dropColumn(['unpushed_commits_error', 'unpushed_commits_attempts', 'unpushed_commits_at']);
        });
    }
};
