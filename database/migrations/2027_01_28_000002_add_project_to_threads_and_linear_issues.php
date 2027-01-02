<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('threads', function (Blueprint $table) {
            $table->foreignId('project_id')->nullable()->constrained()->nullOnDelete();
            $table->char('runner_project_fingerprint', 64)->nullable();
        });

        Schema::table('thread_linear_issues', function (Blueprint $table) {
            $table->string('linear_project_id', 64)->nullable()->index();
            $table->string('linear_project_name')->nullable();
            $table->boolean('is_linear_project_offered')->default(false);
            $table->dateTime('linear_project_seen_at')->nullable();
            // False for the tickets that threads had before projects existed: their first read moves nothing.
            $table->boolean('is_project_unread')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('threads', function (Blueprint $table) {
            $table->dropConstrainedForeignId('project_id');
            $table->dropColumn('runner_project_fingerprint');
        });

        Schema::table('thread_linear_issues', function (Blueprint $table) {
            // SQLite cannot drop a column that an index still uses.
            $table->dropIndex(['linear_project_id']);
            $table->dropColumn(['linear_project_id', 'linear_project_name', 'is_linear_project_offered', 'linear_project_seen_at', 'is_project_unread']);
        });
    }
};
