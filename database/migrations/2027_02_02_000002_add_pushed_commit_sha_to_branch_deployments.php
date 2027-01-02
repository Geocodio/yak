<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('branch_deployments', function (Blueprint $table): void {
            $table->string('pushed_commit_sha')->nullable()->after('current_commit_sha');
        });
    }

    public function down(): void
    {
        Schema::table('branch_deployments', function (Blueprint $table): void {
            $table->dropColumn('pushed_commit_sha');
        });
    }
};
