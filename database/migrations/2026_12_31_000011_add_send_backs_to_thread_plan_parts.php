<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('thread_plan_parts') && ! Schema::hasColumn('thread_plan_parts', 'send_backs')) {
            Schema::table('thread_plan_parts', function (Blueprint $table): void {
                $table->unsignedTinyInteger('send_backs')->default(0);
                $table->timestamp('sent_back_at')->nullable();
                $table->string('sent_back_sha', 64)->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (['send_backs', 'sent_back_at', 'sent_back_sha'] as $column) {
            if (Schema::hasColumn('thread_plan_parts', $column)) {
                Schema::table('thread_plan_parts', fn (Blueprint $table) => $table->dropColumn($column));
            }
        }
    }
};
