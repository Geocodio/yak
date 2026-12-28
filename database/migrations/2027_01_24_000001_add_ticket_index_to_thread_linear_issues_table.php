<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The start screen looks up the threads of the listed tickets. The unique index starts with the thread, so it does not help there.
     */
    public function up(): void
    {
        if (! Schema::hasIndex('thread_linear_issues', ['linear_issue_id'])) {
            Schema::table('thread_linear_issues', function (Blueprint $table) {
                $table->index('linear_issue_id');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasIndex('thread_linear_issues', ['linear_issue_id'])) {
            Schema::table('thread_linear_issues', function (Blueprint $table) {
                $table->dropIndex(['linear_issue_id']);
            });
        }
    }
};
