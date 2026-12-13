<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * An automation that exists already stays private while its person has an account of their own that it runs on or could run on.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('automations') || Schema::hasColumn('automations', 'is_private')) {
            return;
        }

        Schema::table('automations', function (Blueprint $table): void {
            $table->boolean('is_private')->default(false);
        });

        $personal = DB::table('claude_accounts')->whereNotNull('owner_user_id');

        DB::table('automations')
            ->whereIn('claude_account_id', $personal->clone()->select('id'))
            ->orWhere(fn ($query) => $query->whereNull('claude_account_id')->whereIn('created_by_user_id', $personal->clone()->select('owner_user_id')))
            ->update(['is_private' => true]);
    }

    public function down(): void
    {
        if (Schema::hasColumn('automations', 'is_private')) {
            Schema::table('automations', function (Blueprint $table): void {
                $table->dropColumn('is_private');
            });
        }
    }
};
