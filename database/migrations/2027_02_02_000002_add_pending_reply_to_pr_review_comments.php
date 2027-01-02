<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pr_review_comments', function (Blueprint $table): void {
            $table->text('pending_reply')->nullable()->after('resolution_reply_github_id');
        });
    }

    public function down(): void
    {
        Schema::table('pr_review_comments', function (Blueprint $table): void {
            $table->dropColumn('pending_reply');
        });
    }
};
