<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pr_review_comments', function (Blueprint $table): void {
            $table->string('proof_status')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('pr_review_comments', function (Blueprint $table): void {
            $table->dropColumn('proof_status');
        });
    }
};
