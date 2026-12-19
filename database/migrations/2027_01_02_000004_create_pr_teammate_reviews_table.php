<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pr_teammate_reviews', function (Blueprint $table): void {
            $table->id();
            $table->string('repo');
            $table->unsignedInteger('pr_number');
            $table->string('pr_url');
            $table->unsignedBigInteger('github_review_id');
            $table->string('author_login');
            $table->string('state', 24);
            $table->text('body')->nullable();
            $table->string('commit_sha', 64)->nullable();
            $table->string('url')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamps();
            $table->unique(['pr_url', 'github_review_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pr_teammate_reviews');
    }
};
