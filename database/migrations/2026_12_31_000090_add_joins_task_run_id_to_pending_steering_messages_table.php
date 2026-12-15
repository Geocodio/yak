<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('pending_steering_messages', 'joins_task_run_id')) {
            return;
        }

        Schema::table('pending_steering_messages', function (Blueprint $table): void {
            // The turn that was still being prepared when this message was sent: the message joins it once it starts.
            $table->unsignedBigInteger('joins_task_run_id')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('pending_steering_messages', function (Blueprint $table): void {
            $table->dropIndex(['joins_task_run_id']);
            $table->dropColumn('joins_task_run_id');
        });
    }
};
