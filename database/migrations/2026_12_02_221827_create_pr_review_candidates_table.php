<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pr_review_candidates', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('pr_review_id')->constrained('pr_reviews')->cascadeOnDelete();
            $table->foreignId('yak_task_id')->constrained('tasks')->cascadeOnDelete();
            $table->foreignId('pr_review_comment_id')->nullable()->constrained('pr_review_comments')->nullOnDelete();
            $table->string('source');
            $table->json('raised_by');
            $table->string('file_path');
            $table->unsignedInteger('line_number');
            $table->string('severity');
            $table->string('category');
            $table->text('claim');
            $table->text('failure_scenario')->nullable();
            $table->string('outcome');
            $table->text('evidence')->nullable();
            $table->text('proof_command')->nullable();
            $table->text('proof_output')->nullable();
            $table->string('proof_script_path')->nullable();
            $table->longText('proof_script')->nullable();
            $table->text('suggestion')->nullable();
            $table->text('question')->nullable();
            $table->string('placement');
            $table->timestamps();

            $table->index('pr_review_id');
            $table->index('outcome');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pr_review_candidates');
    }
};
