<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('threads', 'first_comment_at')) {
            Schema::table('threads', function (Blueprint $table) {
                $table->timestamp('first_comment_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('threads', 'first_comment_at')) {
            Schema::table('threads', function (Blueprint $table) {
                $table->dropColumn('first_comment_at');
            });
        }
    }
};
