<?php

use App\Support\Backfills\BackfillThreadTurnMessageAuthors;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('thread_turn_messages', function (Blueprint $table) {
            $table->foreignId('author_user_id')->nullable()->after('author_name')->constrained('users')->nullOnDelete();
        });

        (new BackfillThreadTurnMessageAuthors)->run();
    }

    public function down(): void
    {
        Schema::table('thread_turn_messages', function (Blueprint $table) {
            $table->dropConstrainedForeignId('author_user_id');
        });
    }
};
