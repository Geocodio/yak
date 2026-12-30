<?php

use App\Services\Threads\LinkOlderIdeaBuilds;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        app(LinkOlderIdeaBuilds::class)();
    }
};
