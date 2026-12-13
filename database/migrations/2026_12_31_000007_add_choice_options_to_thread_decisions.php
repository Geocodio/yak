<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('thread_decisions') && ! Schema::hasColumn('thread_decisions', 'choice_options')) {
            Schema::table('thread_decisions', function (Blueprint $table) {
                $table->json('choice_options')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('thread_decisions', 'choice_options')) {
            Schema::table('thread_decisions', function (Blueprint $table) {
                $table->dropColumn('choice_options');
            });
        }
    }
};
