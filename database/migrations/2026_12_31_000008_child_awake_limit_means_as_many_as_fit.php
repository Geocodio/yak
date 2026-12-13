<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * New threads start with 0 (as many sub-threads as fit). Open main threads that still carry the old
     * default of 3 take the new meaning; a number a person chose stays.
     */
    public function up(): void
    {
        if (! Schema::hasColumn('threads', 'child_awake_limit')) {
            return;
        }

        Schema::table('threads', fn ($table) => $table->unsignedSmallInteger('child_awake_limit')->default(0)->change());

        DB::table('threads')->where('child_awake_limit', 3)->where('status', 'open')->whereNull('parent_thread_id')->update(['child_awake_limit' => 0]);
    }

    public function down(): void
    {
        if (Schema::hasColumn('threads', 'child_awake_limit')) {
            Schema::table('threads', fn ($table) => $table->unsignedSmallInteger('child_awake_limit')->default(3)->change());
        }
    }
};
