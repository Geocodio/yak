<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pr_review_skips', function (Blueprint $table): void {
            $table->id();
            $table->string('repo');
            $table->unsignedInteger('pr_number');
            $table->string('pr_url')->unique();
            $table->string('head_sha', 64)->nullable();
            $table->string('code', 40);
            $table->string('reason');
            $table->timestamp('skipped_at');
            $table->timestamps();
            $table->index(['repo', 'pr_number']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pr_review_skips');
    }
};
