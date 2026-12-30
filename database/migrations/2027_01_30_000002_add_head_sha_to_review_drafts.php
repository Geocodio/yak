<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The newest commit the person had on screen when they last wrote a comment. The review on GitHub starts there, also
     * when the comment is on a line of an older commit.
     */
    public function up(): void
    {
        Schema::table('review_drafts', function (Blueprint $table) {
            $table->string('head_sha', 64)->nullable()->after('number');
        });
    }

    public function down(): void
    {
        Schema::table('review_drafts', function (Blueprint $table) {
            $table->dropColumn('head_sha');
        });
    }
};
