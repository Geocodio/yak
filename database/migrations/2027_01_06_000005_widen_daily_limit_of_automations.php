<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The Sentry job's runs per day is the team Sentry daily limit, which allows up to 1000, so the column holds more than 255.
 * Runs before the built-in rows are made, as the Sentry row starts from that limit.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('automations', function (Blueprint $table): void {
            $table->unsignedSmallInteger('daily_limit')->default(4)->change();
        });
    }
};
