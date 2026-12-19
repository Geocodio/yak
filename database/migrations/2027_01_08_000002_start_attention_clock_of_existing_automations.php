<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('automations')->whereNull('last_attended_at')->update(['last_attended_at' => now()]);
    }

    public function down(): void {}
};
