<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Each person's unsent picks and note on a review question card, so they survive a reload, another device or a send
 * that failed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('review_question_cards', function (Blueprint $table) {
            $table->json('drafts')->nullable()->after('steps');
        });
    }

    public function down(): void
    {
        Schema::table('review_question_cards', function (Blueprint $table) {
            $table->dropColumn('drafts');
        });
    }
};
