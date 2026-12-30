<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('threads', function (Blueprint $table) {
            $table->json('brief_files')->nullable();
        });
        Schema::table('thread_plan_parts', function (Blueprint $table) {
            $table->json('files')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('threads', function (Blueprint $table) {
            $table->dropColumn('brief_files');
        });
        Schema::table('thread_plan_parts', function (Blueprint $table) {
            $table->dropColumn('files');
        });
    }
};
