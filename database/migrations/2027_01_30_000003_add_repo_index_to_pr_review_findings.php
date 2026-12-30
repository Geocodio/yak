<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** The reviews list asks for the open findings of all its pull requests at once. */
    public function up(): void
    {
        Schema::table('pr_review_findings', function (Blueprint $table): void {
            $table->index(['repo', 'pr_number']);
        });
    }

    public function down(): void
    {
        Schema::table('pr_review_findings', function (Blueprint $table): void {
            $table->dropIndex(['repo', 'pr_number']);
        });
    }
};
