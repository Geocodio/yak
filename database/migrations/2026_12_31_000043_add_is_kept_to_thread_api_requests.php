<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** A request that Claude sent with `keep: false` is not kept: the list never shows it and it ends with its answer. */
    public function up(): void
    {
        if (! Schema::hasColumn('thread_api_requests', 'is_kept')) {
            Schema::table('thread_api_requests', function (Blueprint $table): void {
                $table->boolean('is_kept')->default(true);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('thread_api_requests', 'is_kept')) {
            Schema::table('thread_api_requests', function (Blueprint $table): void {
                $table->dropColumn('is_kept');
            });
        }
    }
};
