<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('connections')) {
            Schema::create('connections', function (Blueprint $table) {
                $table->id();
                $table->string('public_id', 8)->unique();
                $table->string('name', 60)->unique();
                $table->string('slug', 40)->unique();
                $table->string('description')->nullable();
                $table->string('kind', 16);
                $table->string('url')->nullable();
                $table->string('auth', 16)->default('none');
                $table->string('account_mode', 16)->default('shared');
                $table->string('access', 16)->default('everyone');
                $table->boolean('is_sensitive')->default(false);
                $table->json('allowed_tools')->nullable();
                $table->json('tools')->nullable();
                $table->timestamp('tools_checked_at')->nullable();
                $table->string('last_error')->nullable();
                $table->text('oauth_client')->nullable();
                $table->boolean('is_active')->default(true);
                $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('connection_users')) {
            Schema::create('connection_users', function (Blueprint $table) {
                $table->foreignId('connection_id')->constrained()->cascadeOnDelete();
                $table->foreignId('user_id')->constrained()->cascadeOnDelete();

                $table->unique(['connection_id', 'user_id']);
            });
        }

        if (! Schema::hasTable('connection_credentials')) {
            Schema::create('connection_credentials', function (Blueprint $table) {
                $table->id();
                $table->foreignId('connection_id')->constrained()->cascadeOnDelete();
                $table->foreignId('user_id')->nullable()->constrained()->cascadeOnDelete();
                $table->text('secret');
                $table->timestamp('expires_at')->nullable();
                $table->timestamp('broken_at')->nullable();
                $table->timestamps();

                $table->unique(['connection_id', 'user_id']);
            });
        }

        if (! Schema::hasTable('connection_calls')) {
            Schema::create('connection_calls', function (Blueprint $table) {
                $table->id();
                $table->foreignId('connection_id')->constrained()->cascadeOnDelete();
                $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
                $table->foreignId('thread_id')->nullable()->constrained()->nullOnDelete();
                $table->string('call_id');
                $table->string('tool');
                $table->text('input');
                $table->boolean('is_error')->default(false);
                $table->string('error')->nullable();
                $table->integer('duration_ms')->nullable();
                $table->timestamp('created_at')->nullable();

                $table->index(['connection_id', 'id']);
            });
        }

        if (! Schema::hasTable('thread_connection_uses')) {
            Schema::create('thread_connection_uses', function (Blueprint $table) {
                $table->id();
                $table->foreignId('root_thread_id')->constrained('threads')->cascadeOnDelete();
                $table->foreignId('connection_id')->constrained()->cascadeOnDelete();
                $table->foreignId('first_used_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('created_at')->nullable();

                $table->unique(['root_thread_id', 'connection_id']);
            });
        }

        if (! Schema::hasTable('thread_connection_requests')) {
            Schema::create('thread_connection_requests', function (Blueprint $table) {
                $table->id();
                $table->foreignId('thread_id')->constrained()->cascadeOnDelete();
                $table->foreignId('connection_id')->constrained()->cascadeOnDelete();
                $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
                $table->string('kind', 16);
                $table->string('state', 16)->default('open');
                $table->foreignId('decided_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        foreach (['thread_connection_requests', 'thread_connection_uses', 'connection_calls', 'connection_credentials', 'connection_users', 'connections'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
