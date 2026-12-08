<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('threads', 'last_note_number')) {
            Schema::table('threads', function (Blueprint $table) {
                $table->unsignedInteger('last_note_number')->default(0);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('threads', 'last_note_number')) {
            Schema::table('threads', function (Blueprint $table) {
                $table->dropColumn('last_note_number');
            });
        }
    }
};
