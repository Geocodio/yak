<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('thread_diff_files', function (Blueprint $table) {
            $table->unsignedBigInteger('size_bytes')->nullable()->after('is_binary');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('thread_diff_files', function (Blueprint $table) {
            $table->dropColumn('size_bytes');
        });
    }
};
