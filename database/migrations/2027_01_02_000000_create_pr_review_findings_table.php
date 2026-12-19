<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pr_review_findings', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('pr_review_id')->constrained('pr_reviews')->cascadeOnDelete();
            $table->foreignId('pr_review_comment_id')->nullable()->constrained('pr_review_comments')->nullOnDelete();
            $table->foreignId('pr_review_candidate_id')->nullable()->constrained('pr_review_candidates')->nullOnDelete();
            $table->string('repo');
            $table->unsignedInteger('pr_number');
            $table->string('pr_url');
            $table->unsignedInteger('round');
            $table->string('review_scope', 16);
            $table->string('source', 16);
            $table->unsignedInteger('finding_number')->nullable();
            $table->string('file_path');
            $table->unsignedInteger('start_line')->nullable();
            $table->unsignedInteger('line_number');
            $table->string('severity', 16);
            $table->string('category');
            $table->text('body');
            $table->boolean('is_suggestion')->default(false);
            $table->boolean('is_question')->default(false);
            $table->string('placement', 16);
            $table->string('resolution_status', 24)->nullable();
            $table->string('lines_hash', 64)->nullable();
            $table->string('proof_status')->nullable();
            $table->timestamps();
            $table->index(['pr_url', 'resolution_status']);
            $table->index(['pr_review_id', 'placement']);
            $table->index('pr_review_comment_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pr_review_findings');
    }
};
