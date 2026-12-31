<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ask_messages', function (Blueprint $table) {
            // The thread that Yak prepared with its answer. Encrypted, as the text of the question is.
            $table->longText('thread_draft')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('ask_messages', function (Blueprint $table) {
            $table->dropColumn('thread_draft');
        });
    }
};
