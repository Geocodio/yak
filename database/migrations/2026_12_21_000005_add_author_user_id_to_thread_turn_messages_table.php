<?php

use App\Support\Backfills\BackfillThreadTurnMessageAuthors;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('thread_turn_messages', 'author_user_id')) {
            Schema::table('thread_turn_messages', function (Blueprint $table) {
                $table->foreignId('author_user_id')->nullable()->after('author_name')->constrained('users')->nullOnDelete();
            });
        }

        if (! collect(Schema::getIndexes('drained_send_keys'))->contains(fn (array $index): bool => $index['columns'] === ['message_uuid'])) {
            Schema::table('drained_send_keys', function (Blueprint $table) {
                $table->index('message_uuid');
            });
        }

        (new BackfillThreadTurnMessageAuthors)->run();
    }

    public function down(): void
    {
        Schema::table('thread_turn_messages', function (Blueprint $table) {
            $table->dropConstrainedForeignId('author_user_id');
        });
    }
};
