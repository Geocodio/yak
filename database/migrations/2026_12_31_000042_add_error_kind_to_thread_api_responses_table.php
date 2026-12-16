<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('thread_api_responses') && ! Schema::hasColumn('thread_api_responses', 'error_kind')) {
            Schema::table('thread_api_responses', function (Blueprint $table): void {
                $table->string('error_kind', 16)->nullable()->after('error');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('thread_api_responses', 'error_kind')) {
            Schema::table('thread_api_responses', function (Blueprint $table): void {
                $table->dropColumn('error_kind');
            });
        }
    }
};
