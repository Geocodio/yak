<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ask_messages', function (Blueprint $table) {
            // The thread the person started from this question.
            $table->foreignId('thread_id')->nullable()->constrained()->nullOnDelete();
            $table->dateTime('seen_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('ask_messages', function (Blueprint $table) {
            $table->dropConstrainedForeignId('thread_id');
            $table->dropColumn('seen_at');
        });
    }
};
