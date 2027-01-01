<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('threads', function (Blueprint $table): void {
            $table->timestamp('work_saved_at')->nullable();
            $table->json('left_sandbox_servers')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('threads', function (Blueprint $table): void {
            $table->dropColumn(['work_saved_at', 'left_sandbox_servers']);
        });
    }
};
