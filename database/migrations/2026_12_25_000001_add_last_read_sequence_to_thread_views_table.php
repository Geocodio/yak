<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('thread_views', 'last_read_sequence')) {
            Schema::table('thread_views', function (Blueprint $table) {
                $table->unsignedBigInteger('last_read_sequence')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('thread_views', 'last_read_sequence')) {
            Schema::table('thread_views', function (Blueprint $table) {
                $table->dropColumn('last_read_sequence');
            });
        }
    }
};
