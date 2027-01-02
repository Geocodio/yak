<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Every live data copy is settled once more at its next start, which also makes its folder listable. */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('dataset_clones')->whereNull('destroyed_at')->update(['settled_at' => null]);
    }

    public function down(): void
    {
        // Settling a copy again changes nothing, so there is nothing to put back.
    }
};
