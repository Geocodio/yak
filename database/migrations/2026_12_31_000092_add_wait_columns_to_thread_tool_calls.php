<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('thread_tool_calls', function (Blueprint $table) {
            $table->unsignedBigInteger('waits_for_thread_id')->nullable()->index();
            $table->string('wait_snapshot')->nullable();
            $table->timestamp('wait_until')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('thread_tool_calls', function (Blueprint $table) {
            $table->dropIndex(['waits_for_thread_id']);
            $table->dropColumn(['waits_for_thread_id', 'wait_snapshot', 'wait_until']);
        });
    }
};
