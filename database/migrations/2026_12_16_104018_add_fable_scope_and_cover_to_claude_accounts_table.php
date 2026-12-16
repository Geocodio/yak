<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('claude_accounts', function (Blueprint $table): void {
            $table->string('fable_usage_scope', 64)->nullable();
            $table->foreignId('covered_by_account_id')->nullable()->constrained('claude_accounts')->nullOnDelete();
            $table->dateTime('covered_until')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('claude_accounts', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('covered_by_account_id');
            $table->dropColumn(['fable_usage_scope', 'covered_until']);
        });
    }
};
