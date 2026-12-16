<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('thread_api_responses') && ! Schema::hasColumn('thread_api_responses', 'base_branch_port')) {
            Schema::table('thread_api_responses', function (Blueprint $table): void {
                $table->unsignedSmallInteger('base_branch_port')->nullable()->after('error_kind');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('thread_api_responses', 'base_branch_port')) {
            Schema::table('thread_api_responses', function (Blueprint $table): void {
                $table->dropColumn('base_branch_port');
            });
        }
    }
};
