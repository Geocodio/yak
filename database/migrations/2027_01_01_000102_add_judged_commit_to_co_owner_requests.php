<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('co_owner_requests') && ! Schema::hasColumn('co_owner_requests', 'judged_commit_sha')) {
            Schema::table('co_owner_requests', function (Blueprint $table): void {
                $table->string('judged_commit_sha')->nullable();
            });
        }
    }
};
