<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->json('list_arrangements')->nullable();
        });

        Schema::table('thread_list_views', function (Blueprint $table): void {
            $table->json('options')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('thread_list_views', function (Blueprint $table): void {
            $table->dropColumn('options');
        });

        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('list_arrangements');
        });
    }
};
