<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ask_messages', function (Blueprint $table) {
            // The page makes it, so a question that it sends again after a lost answer is not asked twice.
            $table->uuid('send_key')->nullable();
            // The sensitive connections whose data this answer can hold, also through an earlier answer.
            $table->json('sensitive_connection_ids')->nullable();
            $table->unique(['user_id', 'send_key']);
        });
    }

    public function down(): void
    {
        Schema::table('ask_messages', function (Blueprint $table) {
            $table->dropUnique(['user_id', 'send_key']);
            $table->dropColumn(['send_key', 'sensitive_connection_ids']);
        });
    }
};
