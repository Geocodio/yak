<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('thread_plans') && ! Schema::hasColumn('thread_plans', 'requested_by_user_id')) {
            Schema::table('thread_plans', function (Blueprint $table): void {
                $table->foreignId('requested_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('thread_plans', 'requested_by_user_id')) {
            Schema::table('thread_plans', fn (Blueprint $table) => $table->dropConstrainedForeignId('requested_by_user_id'));
        }
    }
};
