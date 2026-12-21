<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('review_address_items', function (Blueprint $table) {
            $table->text('review_answer')->nullable()->after('why');
        });
    }

    public function down(): void
    {
        Schema::table('review_address_items', function (Blueprint $table) {
            $table->dropColumn('review_answer');
        });
    }
};
