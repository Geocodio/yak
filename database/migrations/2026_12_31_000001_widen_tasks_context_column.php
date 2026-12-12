<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Channels store request payloads here, such as a pull request description, with no size bound. */
    public function up(): void
    {
        Schema::table('tasks', function (Blueprint $table) {
            $table->longText('context')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('tasks', function (Blueprint $table) {
            $table->text('context')->nullable()->change();
        });
    }
};
