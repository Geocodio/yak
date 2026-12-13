<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('thread_plans') && ! Schema::hasColumn('thread_plans', 'joint_test_tries')) {
            Schema::table('thread_plans', function (Blueprint $table): void {
                $table->unsignedTinyInteger('joint_test_tries')->default(0);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('thread_plans') && Schema::hasColumn('thread_plans', 'joint_test_tries')) {
            Schema::table('thread_plans', function (Blueprint $table): void {
                $table->dropColumn('joint_test_tries');
            });
        }
    }
};
