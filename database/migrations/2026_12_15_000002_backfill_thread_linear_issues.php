<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Artisan;

return new class extends Migration
{
    /**
     * Links the ticket of every open Linear-started thread, so those threads keep getting updates. Running it again
     * leaves the rows as they are.
     */
    public function up(): void
    {
        Artisan::call('yak:backfill-thread-linear-issues');
    }
};
