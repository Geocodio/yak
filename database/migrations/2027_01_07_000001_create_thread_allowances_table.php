<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('thread_allowances', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('thread_id')->constrained()->cascadeOnDelete();
            $table->string('scope', 200);
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('step_hold_id')->nullable();
            $table->timestamp('removed_at')->nullable();
            $table->unsignedBigInteger('removed_by_user_id')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->unsignedBigInteger('thread_session_id')->nullable();
            $table->timestamps();
        });

        Schema::table('step_holds', function (Blueprint $table) {
            $table->timestamp('reply_sent_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('step_holds', function (Blueprint $table) {
            $table->dropColumn('reply_sent_at');
        });
        Schema::dropIfExists('thread_allowances');
    }
};
