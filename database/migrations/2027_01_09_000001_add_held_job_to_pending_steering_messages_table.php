<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pending_steering_messages', function (Blueprint $table) {
            $table->longText('held_job')->nullable();
            // The held steps this message answers: only it passes their gate.
            $table->json('answers_hold_ids')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('pending_steering_messages', function (Blueprint $table) {
            $table->dropColumn(['held_job', 'answers_hold_ids']);
        });
    }
};
