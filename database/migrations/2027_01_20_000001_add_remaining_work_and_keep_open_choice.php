<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('threads', function (Blueprint $table) {
            $table->text('remaining_work')->nullable();
        });

        Schema::table('thread_repositories', function (Blueprint $table) {
            $table->boolean('merge_keeps_open')->nullable();
        });

        Schema::table('armed_merges', function (Blueprint $table) {
            $table->boolean('keeps_open')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('threads', fn (Blueprint $table) => $table->dropColumn('remaining_work'));
        Schema::table('thread_repositories', fn (Blueprint $table) => $table->dropColumn('merge_keeps_open'));
        Schema::table('armed_merges', fn (Blueprint $table) => $table->dropColumn('keeps_open'));
    }
};
