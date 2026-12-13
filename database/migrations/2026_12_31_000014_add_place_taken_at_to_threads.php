<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('threads') && ! Schema::hasColumn('threads', 'place_taken_at')) {
            Schema::table('threads', function (Blueprint $table): void {
                $table->timestamp('place_taken_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('threads') && Schema::hasColumn('threads', 'place_taken_at')) {
            Schema::table('threads', function (Blueprint $table): void {
                $table->dropColumn('place_taken_at');
            });
        }
    }
};
