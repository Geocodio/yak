<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ask_sessions', function (Blueprint $table) {
            // The newest thread of the conversation that Claude heard about.
            $table->unsignedBigInteger('known_thread_id')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('ask_sessions', function (Blueprint $table) {
            $table->dropColumn('known_thread_id');
        });
    }
};
