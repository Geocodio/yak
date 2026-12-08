<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('repositories', 'preview_notes_policy_rewrite_enabled')) {
            Schema::table('repositories', function (Blueprint $table) {
                $table->boolean('preview_notes_policy_rewrite_enabled')->default(false);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('repositories', 'preview_notes_policy_rewrite_enabled')) {
            Schema::table('repositories', function (Blueprint $table) {
                $table->dropColumn('preview_notes_policy_rewrite_enabled');
            });
        }
    }
};
