<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('claude_account_usage_samples', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('claude_account_id')->constrained()->cascadeOnDelete();
            $table->string('window', 16);
            $table->double('utilisation');
            $table->string('status', 32);
            $table->dateTime('resets_at');
            $table->dateTime('bucket_at');
            $table->dateTime('recorded_at');
            $table->unique(['claude_account_id', 'window', 'bucket_at'], 'usage_samples_bucket_unique');
            $table->index(['claude_account_id', 'recorded_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('claude_account_usage_samples');
    }
};
