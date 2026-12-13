<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('automation_runs')) {
            return;
        }

        if (! Schema::hasColumn('automation_runs', 'allowed_writes')) {
            Schema::table('automation_runs', function (Blueprint $table): void {
                $table->json('allowed_writes')->nullable();
            });
        }

        if (! Schema::hasColumn('automation_runs', 'acts_for_user_id')) {
            Schema::table('automation_runs', function (Blueprint $table): void {
                $table->foreignId('acts_for_user_id')->nullable()->constrained('users')->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('automation_runs', 'acts_for_user_id')) {
            Schema::table('automation_runs', function (Blueprint $table): void {
                $table->dropConstrainedForeignId('acts_for_user_id');
            });
        }

        if (Schema::hasColumn('automation_runs', 'allowed_writes')) {
            Schema::table('automation_runs', function (Blueprint $table): void {
                $table->dropColumn('allowed_writes');
            });
        }
    }
};
