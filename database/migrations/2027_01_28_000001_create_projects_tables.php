<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('projects', function (Blueprint $table) {
            $table->id();
            $table->string('public_id', 8)->unique();
            $table->string('name', 120)->index();
            $table->text('instructions')->nullable();
            $table->foreignId('instructions_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('instructions_changed_at')->nullable();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('linear_project_id', 64)->nullable()->unique();
            $table->string('linear_number', 32)->nullable()->index();
            $table->string('linear_name')->nullable();
            $table->string('linear_url', 500)->nullable();
            $table->string('linear_status_type', 32)->nullable();
            $table->dateTime('closed_at')->nullable()->index();
            $table->string('close_reason', 32)->nullable();
            $table->foreignId('closed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->json('reopened')->nullable();
            $table->timestamps();
        });

        Schema::create('project_pins', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['user_id', 'project_id']);
        });

        Schema::create('project_decisions', function (Blueprint $table) {
            $table->id();
            $table->string('public_id', 8)->unique();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->foreignId('thread_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->text('text');
            $table->string('source_key', 100)->nullable();
            $table->dateTime('removed_at')->nullable();
            $table->timestamps();

            $table->index(['project_id', 'removed_at']);
        });

        Schema::create('project_files', function (Blueprint $table) {
            $table->id();
            $table->string('public_id', 26)->unique();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->foreignId('thread_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->json('repositories');
            $table->json('connection_ids');
            $table->unsignedInteger('current_version')->default(1);
            $table->foreignId('kept_beside_file_id')->nullable()->constrained('project_files')->nullOnDelete();
            $table->dateTime('removed_at')->nullable();
            $table->timestamps();

            $table->index(['project_id', 'removed_at']);
        });

        Schema::create('project_file_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_file_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('version');
            $table->string('path', 500);
            $table->char('hash', 64);
            $table->unsignedBigInteger('bytes');
            $table->foreignId('thread_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            // What limits the file at this version, so taking back a later version gives the file back to everyone who had it.
            $table->json('repositories');
            $table->json('connection_ids');
            $table->timestamps();

            $table->unique(['project_file_id', 'version']);
        });

        Schema::create('project_file_uses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_file_id')->constrained()->cascadeOnDelete();
            $table->foreignId('thread_id')->constrained()->cascadeOnDelete();
            $table->foreignId('artifact_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedInteger('given_version')->nullable();
            $table->unsignedInteger('delivered_version')->nullable();
            $table->unsignedInteger('read_version')->nullable();
            $table->dateTime('failed_at')->nullable();
            $table->timestamps();

            $table->unique(['project_file_id', 'thread_id']);
        });

        Schema::create('project_moves', function (Blueprint $table) {
            $table->id();
            $table->string('public_id', 8)->unique();
            $table->foreignId('thread_id')->constrained()->cascadeOnDelete();
            $table->foreignId('from_project_id')->nullable()->constrained('projects')->nullOnDelete();
            $table->foreignId('to_project_id')->nullable()->constrained('projects')->nullOnDelete();
            $table->string('batch', 36)->nullable()->index();
            $table->string('cause', 16);
            $table->string('state', 16);
            $table->foreignId('actor_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('issue_identifier', 64)->nullable();
            $table->json('linear_project')->nullable();
            $table->boolean('was_private')->default(false);
            $table->boolean('has_created_project')->default(false);
            $table->json('closed_before')->nullable();
            $table->timestamps();

            $table->index(['thread_id', 'state']);
        });
    }

    public function down(): void
    {
        foreach (['project_moves', 'project_file_uses', 'project_file_versions', 'project_files', 'project_decisions', 'project_pins', 'projects'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
