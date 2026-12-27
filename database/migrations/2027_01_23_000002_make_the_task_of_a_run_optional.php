<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('task_runs', function (Blueprint $table) {
            $table->unsignedBigInteger('yak_task_id')->nullable()->change();
        });
    }

    /** Runs without a task keep the column optional, so nothing is deleted here. */
    public function down(): void {}
};
