<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('artifacts', 'kept_from_version')) {
            Schema::table('artifacts', function (Blueprint $table) {
                $table->unsignedInteger('kept_from_version')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('artifacts', 'kept_from_version')) {
            Schema::table('artifacts', function (Blueprint $table) {
                $table->dropColumn('kept_from_version');
            });
        }
    }
};
