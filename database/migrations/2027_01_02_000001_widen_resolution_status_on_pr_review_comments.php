<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The status was an enum of fixed, still_outstanding, untouched and withdrawn. A finding the person answered with
 * "don't fix" is `wont_fix`, so the column becomes a string.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pr_review_comments', function (Blueprint $table): void {
            $table->string('resolution_status', 24)->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('pr_review_comments', function (Blueprint $table): void {
            $table->enum('resolution_status', ['fixed', 'still_outstanding', 'untouched', 'withdrawn'])->nullable()->change();
        });
    }
};
