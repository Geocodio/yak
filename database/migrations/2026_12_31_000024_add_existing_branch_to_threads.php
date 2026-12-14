<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('threads', function (Blueprint $table): void {
            $table->boolean('builds_on_existing_branch')->default(false);
            $table->unsignedInteger('started_from_pull_request')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('threads', function (Blueprint $table): void {
            $table->dropColumn(['builds_on_existing_branch', 'started_from_pull_request']);
        });
    }
};
