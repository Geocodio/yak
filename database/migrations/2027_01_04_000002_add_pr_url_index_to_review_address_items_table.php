<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Thread pages read the items of a pull request by its URL alone.
        Schema::table('review_address_items', function (Blueprint $table): void {
            $table->index('pr_url');
        });
    }

    public function down(): void
    {
        Schema::table('review_address_items', function (Blueprint $table): void {
            $table->dropIndex(['pr_url']);
        });
    }
};
