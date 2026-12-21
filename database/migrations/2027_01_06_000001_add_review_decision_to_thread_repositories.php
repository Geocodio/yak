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
        Schema::table('thread_repositories', function (Blueprint $table) {
            $table->string('pull_request_review_decision', 20)->nullable()->after('pull_request_requested_reviewers');
            $table->unsignedTinyInteger('pull_request_required_approvals')->nullable()->after('pull_request_review_decision');
            $table->timestamp('pull_request_review_requested_at')->nullable()->after('pull_request_required_approvals');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('thread_repositories', function (Blueprint $table) {
            $table->dropColumn(['pull_request_review_decision', 'pull_request_required_approvals', 'pull_request_review_requested_at']);
        });
    }
};
