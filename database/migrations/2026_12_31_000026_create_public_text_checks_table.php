<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('public_text_checks')) {
            return;
        }

        Schema::create('public_text_checks', function (Blueprint $table): void {
            $table->id();
            $table->string('public_id', 16)->unique();
            $table->foreignId('root_thread_id')->constrained('threads')->cascadeOnDelete();
            $table->foreignId('from_thread_id')->constrained('threads')->cascadeOnDelete();
            $table->foreignId('to_thread_id')->constrained('threads')->cascadeOnDelete();
            $table->string('kind', 16);
            $table->longText('text');
            $table->longText('sent_text')->nullable();
            $table->string('reason', 200)->nullable();
            $table->unsignedInteger('revision')->default(1);
            $table->string('state', 16)->default('waiting');
            $table->foreignId('decided_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamps();

            $table->index(['to_thread_id', 'kind', 'state']);
            $table->index(['root_thread_id', 'state']);
            $table->index(['state', 'delivered_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('public_text_checks');
    }
};
