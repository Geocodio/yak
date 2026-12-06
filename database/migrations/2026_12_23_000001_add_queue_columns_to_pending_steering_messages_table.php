<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('pending_steering_messages', 'position')) {
            Schema::table('pending_steering_messages', function (Blueprint $table) {
                $table->unsignedInteger('position')->nullable();
            });
        }

        if (! Schema::hasColumn('pending_steering_messages', 'starts_as')) {
            Schema::table('pending_steering_messages', function (Blueprint $table) {
                $table->string('starts_as', 32)->nullable();
            });
        }

        // A channel message queued on a task chain (no uuid: it never came from a thread turn) runs as its own follow-up task.
        DB::table('pending_steering_messages')
            ->whereNull('uuid')
            ->whereNull('starts_as')
            ->whereIn('source', ['slack', 'linear', 'github_review'])
            ->update(['starts_as' => 'follow_up_task']);
    }

    public function down(): void
    {
        foreach (['starts_as', 'position'] as $column) {
            if (Schema::hasColumn('pending_steering_messages', $column)) {
                Schema::table('pending_steering_messages', function (Blueprint $table) use ($column) {
                    $table->dropColumn($column);
                });
            }
        }
    }
};
