<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pr_review_ratings', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('pr_review_finding_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('github_login')->nullable();
            $table->string('value', 8);
            $table->string('reason', 32)->nullable();
            $table->text('note')->nullable();
            $table->unsignedBigInteger('github_reaction_id')->nullable();
            $table->string('github_reaction_content', 4)->nullable();
            $table->string('github_status', 16)->nullable();
            $table->timestamps();
            $table->unique(['pr_review_finding_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pr_review_ratings');
    }
};
