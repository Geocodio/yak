<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * A thread that started on a person's computer was given the standing instructions once. Open threads get the
     * current text, which now tells Claude to raise a decision when a request would undo another person's finished work, with their next turn.
     */
    public function up(): void
    {
        DB::table('threads')->where('status', 'open')->whereNotNull('standing_instructions_delivered_at')->update(['standing_instructions_delivered_at' => null]);
    }

    /**
     * Nothing to undo: a thread that receives the standing instructions again records the time anew.
     */
    public function down(): void {}
};
