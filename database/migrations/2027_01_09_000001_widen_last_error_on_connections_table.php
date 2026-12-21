<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The settings page shows a failed check's full error, which can be longer than a string column holds.
     */
    public function up(): void
    {
        Schema::table('connections', function (Blueprint $table) {
            $table->text('last_error')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('connections', function (Blueprint $table) {
            $table->string('last_error')->nullable()->change();
        });
    }
};
