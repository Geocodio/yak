<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('threads', function (Blueprint $table): void {
            $table->json('prompt_pushable_repositories')->nullable();
            $table->json('runner_pushable_repositories')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('threads', function (Blueprint $table): void {
            $table->dropColumn(['prompt_pushable_repositories', 'runner_pushable_repositories']);
        });
    }
};
