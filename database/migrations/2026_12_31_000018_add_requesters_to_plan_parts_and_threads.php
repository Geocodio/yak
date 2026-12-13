<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('thread_plan_parts') && ! Schema::hasColumn('thread_plan_parts', 'requested_by_user_id')) {
            Schema::table('thread_plan_parts', function (Blueprint $table): void {
                $table->foreignId('requested_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->json('asked_by_user_ids')->nullable();
            });

            foreach (DB::table('thread_plans')->whereNotNull('requested_by_user_id')->pluck('requested_by_user_id', 'id') as $planId => $userId) {
                DB::table('thread_plan_parts')->where('thread_plan_id', $planId)->update(['requested_by_user_id' => $userId]);
            }
        }

        if (! Schema::hasColumn('threads', 'brief_by_user_id')) {
            Schema::table('threads', function (Blueprint $table): void {
                // No foreign key: the brief of a person without an account any more still belongs to nobody else.
                $table->unsignedBigInteger('brief_by_user_id')->nullable();
                $table->json('asked_by_user_ids')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('thread_plan_parts', 'requested_by_user_id')) {
            Schema::table('thread_plan_parts', function (Blueprint $table): void {
                $table->dropConstrainedForeignId('requested_by_user_id');
                $table->dropColumn('asked_by_user_ids');
            });
        }

        if (Schema::hasColumn('threads', 'brief_by_user_id')) {
            Schema::table('threads', fn (Blueprint $table) => $table->dropColumn(['brief_by_user_id', 'asked_by_user_ids']));
        }
    }
};
