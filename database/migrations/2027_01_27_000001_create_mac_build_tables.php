<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Build Macs and the runs that threads queue for them.
     *
     * Each step checks first, so a run that was cut off part-way can run again.
     */
    public function up(): void
    {
        if (! Schema::hasTable('build_macs')) {
            Schema::create('build_macs', function (Blueprint $table): void {
                $table->id();
                $table->string('name', 64)->unique();
                $table->char('token_hash', 64)->unique();
                $table->string('state', 16)->default('active');
                $table->unsignedTinyInteger('slots')->default(1);
                $table->string('version', 64)->nullable();
                $table->string('macos', 64)->nullable();
                $table->string('xcode', 64)->nullable();
                $table->unsignedBigInteger('memory_bytes')->nullable();
                $table->unsignedBigInteger('free_disk_bytes')->nullable();
                $table->string('problem', 500)->nullable();
                $table->json('vms')->nullable();
                $table->timestamp('last_reported_at')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('mac_runs')) {
            Schema::create('mac_runs', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('thread_id')->nullable()->constrained()->nullOnDelete();
                $table->unsignedBigInteger('family_thread_id')->index();
                $table->foreignId('task_run_id')->nullable()->constrained()->nullOnDelete();
                $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
                $table->foreignId('build_mac_id')->nullable()->constrained()->nullOnDelete();
                $table->text('command');
                $table->text('setup')->nullable();
                $table->json('paths');
                $table->unsignedSmallInteger('minutes');
                $table->string('state', 16)->default('waiting')->index();
                $table->unsignedBigInteger('files_bytes');
                $table->char('files_sha256', 64);
                $table->unsignedBigInteger('log_bytes')->default(0);
                $table->unsignedBigInteger('results_bytes')->default(0);
                $table->integer('exit_code')->nullable();
                $table->text('error')->nullable();
                $table->timestamp('claimed_at')->nullable();
                $table->timestamp('started_at')->nullable();
                $table->timestamp('stop_requested_at')->nullable();
                $table->timestamp('finished_at')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasColumn('repositories', 'mac_builds_enabled')) {
            Schema::table('repositories', function (Blueprint $table): void {
                $table->boolean('mac_builds_enabled')->default(false);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('repositories', 'mac_builds_enabled')) {
            Schema::table('repositories', function (Blueprint $table): void {
                $table->dropColumn('mac_builds_enabled');
            });
        }
        Schema::dropIfExists('mac_runs');
        Schema::dropIfExists('build_macs');
    }
};
