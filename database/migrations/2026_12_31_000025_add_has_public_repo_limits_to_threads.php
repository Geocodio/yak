<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('threads', 'has_public_repo_limits')) {
            Schema::table('threads', function (Blueprint $table): void {
                $table->boolean('has_public_repo_limits')->default(false);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('threads', 'has_public_repo_limits')) {
            Schema::table('threads', function (Blueprint $table): void {
                $table->dropColumn('has_public_repo_limits');
            });
        }
    }
};
