<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Artisan;

return new class extends Migration
{
    /**
     * Links the ticket of every Linear-started thread, open or closed, so a prompt in a ticket's session always reaches its thread. Running it again
     * leaves the rows as they are.
     */
    public function up(): void
    {
        Artisan::call('yak:backfill-thread-linear-issues');
    }
};
