<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('one_password_vaults', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->text('token')->nullable();
            $table->text('pending_token')->nullable();
            $table->string('vault_id', 64)->nullable();
            $table->string('name')->nullable();
            $table->unsignedInteger('items_count')->nullable();
            $table->timestamp('checked_at')->nullable();
            $table->timestamp('broken_at')->nullable();
            $table->unsignedInteger('read_round')->default(0);
            $table->timestamps();
        });

        Schema::create('thread_secret_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('thread_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('task_run_id')->nullable();
            $table->string('variable', 64);
            $table->string('label', 120);
            $table->string('reason', 200);
            $table->json('hosts');
            $table->string('visible_because', 200)->nullable();
            $table->boolean('wants_username')->default(false);
            $table->string('chosen_item_id', 64)->nullable();
            $table->text('approval')->nullable();
            $table->string('state', 16)->default('open');
            $table->timestamps();
            $table->index(['thread_id', 'state']);
        });

        Schema::create('thread_secrets', function (Blueprint $table) {
            $table->id();
            // The key belongs to the whole family, so it does not name the thread that asked: that one can be deleted.
            $table->foreignId('root_thread_id')->constrained('threads')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('variable', 64);
            $table->string('label', 120);
            $table->string('source', 16);
            $table->text('value')->nullable();
            $table->text('username')->nullable();
            $table->json('hosts');
            $table->string('audience', 16);
            $table->boolean('is_for_public_repos')->default(false);
            $table->timestamp('ended_at')->nullable();
            $table->foreignId('ended_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['root_thread_id', 'ended_at']);
        });

        Schema::create('thread_secret_sandboxes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('thread_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('container');
            $table->string('container_ip', 45)->index();
            $table->string('fingerprint', 64);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('thread_secret_sandboxes');
        Schema::dropIfExists('thread_secrets');
        Schema::dropIfExists('thread_secret_requests');
        Schema::dropIfExists('one_password_vaults');
    }
};
