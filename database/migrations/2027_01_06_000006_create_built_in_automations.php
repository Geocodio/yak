<?php

use App\Services\Automations\BuiltInAutomations;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Gives every built-in job an automation row with its switch, its left-out repositories, its steps and its caps, taken
 * from the settings that held them before. The previous release keeps reading those settings and ignores the rows.
 * A fresh install has no people yet and gets its rows when a job first asks for its switch.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('users')->exists()) {
            app(BuiltInAutomations::class)->ensureRows();
        }
    }
};
