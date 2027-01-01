<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('branch_deployments', function (Blueprint $table): void {
            $table->foreignId('review_user_id')->nullable()->constrained('users')->cascadeOnDelete();
            $table->string('review_side', 8)->nullable();
            $table->json('review_state')->nullable();
        });

        Schema::create('review_case_sets', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('repository_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('pr_number');
            $table->string('head_sha', 64);
            $table->string('base_sha', 64);
            // Set for a case that one person asked for in words. Nobody else sees it.
            $table->foreignId('user_id')->nullable()->constrained()->cascadeOnDelete();
            $table->text('request')->nullable();
            $table->foreignId('yak_task_id')->nullable()->constrained('tasks')->nullOnDelete();
            $table->string('status', 16)->default('picking');
            $table->string('error', 1000)->nullable();
            $table->json('plan')->nullable();
            $table->timestamps();

            $table->index(['repository_id', 'pr_number', 'head_sha']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('review_case_sets');
        // Without its person, a copy would be a preview that everybody opens. The cleanup of old sandboxes deletes its container.
        DB::table('branch_deployments')->whereNotNull('review_user_id')->delete();

        Schema::table('branch_deployments', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('review_user_id');
            $table->dropColumn(['review_side', 'review_state']);
        });
    }
};
