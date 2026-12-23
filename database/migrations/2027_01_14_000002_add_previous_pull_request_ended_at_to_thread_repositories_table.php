<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('thread_repositories', function (Blueprint $table): void {
            // When the pull request before the current one was merged or closed.
            $table->timestamp('previous_pull_request_ended_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('thread_repositories', function (Blueprint $table): void {
            $table->dropColumn('previous_pull_request_ended_at');
        });
    }
};
