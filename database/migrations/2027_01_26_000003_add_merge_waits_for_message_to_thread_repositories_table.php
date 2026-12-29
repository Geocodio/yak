<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('thread_repositories', function (Blueprint $table) {
            $table->boolean('merge_waits_for_message')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('thread_repositories', fn (Blueprint $table) => $table->dropColumn('merge_waits_for_message'));
    }
};
