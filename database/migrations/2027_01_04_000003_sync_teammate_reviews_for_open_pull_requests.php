<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Artisan;

return new class extends Migration
{
    /**
     * Queues the teammate-review sync of every open pull request a thread holds; it calls no outside service itself.
     */
    public function up(): void
    {
        Artisan::call('yak:sync-teammate-reviews');
    }

    public function down(): void {}
};
