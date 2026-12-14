<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('repositories', 'github_visibility')) {
            Schema::table('repositories', function (Blueprint $table): void {
                $table->string('github_visibility')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('repositories', 'github_visibility')) {
            Schema::table('repositories', function (Blueprint $table): void {
                $table->dropColumn('github_visibility');
            });
        }
    }
};
