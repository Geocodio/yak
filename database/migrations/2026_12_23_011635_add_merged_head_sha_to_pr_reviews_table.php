<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pr_reviews', function (Blueprint $table) {
            $table->string('merged_head_sha', 64)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('pr_reviews', function (Blueprint $table) {
            $table->dropColumn('merged_head_sha');
        });
    }
};
