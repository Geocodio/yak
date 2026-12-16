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
        Schema::create('thread_linear_issues', function (Blueprint $table) {
            $table->id();
            $table->foreignId('thread_id')->constrained()->cascadeOnDelete();
            $table->string('linear_issue_id');
            $table->string('identifier');
            $table->string('title');
            $table->string('url');
            $table->string('team_id')->nullable();
            $table->string('state_name')->nullable();
            $table->string('state_type')->nullable();
            $table->string('assignee_name')->nullable();
            $table->string('assignee_email')->nullable();
            $table->string('agent_session_id')->nullable();
            $table->string('attachment_id')->nullable();
            $table->string('origin');
            $table->string('check_state')->nullable();
            $table->foreignId('linked_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('refreshed_at')->nullable();
            $table->timestamps();

            $table->unique(['thread_id', 'linear_issue_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('thread_linear_issues');
    }
};
