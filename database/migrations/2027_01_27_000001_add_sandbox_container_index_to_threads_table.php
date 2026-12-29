<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Without it, an update by container locks every thread and waits for whichever one another transaction holds.
        if (! Schema::hasIndex('threads', ['sandbox_container'])) {
            Schema::table('threads', function (Blueprint $table): void {
                $table->index('sandbox_container');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasIndex('threads', ['sandbox_container'])) {
            Schema::table('threads', function (Blueprint $table): void {
                $table->dropIndex(['sandbox_container']);
            });
        }
    }
};
