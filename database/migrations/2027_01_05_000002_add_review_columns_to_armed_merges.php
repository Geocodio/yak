<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Whether Yak's review was part of the merge, and whether the person only asked to be told.
     */
    public function up(): void
    {
        Schema::table('armed_merges', function (Blueprint $table) {
            $table->boolean('waits_for_review')->default(false);
            $table->boolean('tells_only')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('armed_merges', function (Blueprint $table) {
            $table->dropColumn(['waits_for_review', 'tells_only']);
        });
    }
};
