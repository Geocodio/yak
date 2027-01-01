<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Build Macs and the runs that threads queue for them.
     *
     * On MariaDB the table, each foreign key and each index are separate statements, so an attempt that died
     * part-way leaves the table without some of them. Every step is guarded on its own: a rerun creates what is missing.
     */
    public function up(): void
    {
        if (! Schema::hasTable('build_macs')) {
            Schema::create('build_macs', function (Blueprint $table): void {
                $table->id();
                $table->string('name', 64);
                $table->char('token_hash', 64);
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
                $table->foreignId('thread_id')->nullable();
                $table->unsignedBigInteger('family_thread_id');
                $table->foreignId('task_run_id')->nullable();
                $table->foreignId('user_id')->nullable();
                $table->foreignId('build_mac_id')->nullable();
                $table->text('command');
                $table->text('setup')->nullable();
                $table->json('paths');
                $table->unsignedSmallInteger('minutes');
                $table->string('state', 16)->default('waiting');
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

        Schema::table('build_macs', function (Blueprint $table): void {
            foreach (['name', 'token_hash'] as $column) {
                if (! Schema::hasIndex('build_macs', [$column], 'unique')) {
                    $table->unique($column);
                }
            }
        });

        $foreignKeyColumns = collect(Schema::getForeignKeys('mac_runs'))->pluck('columns');

        Schema::table('mac_runs', function (Blueprint $table) use ($foreignKeyColumns): void {
            foreach (['family_thread_id', 'state'] as $column) {
                if (! Schema::hasIndex('mac_runs', [$column])) {
                    $table->index($column);
                }
            }

            $keys = ['thread_id' => 'threads', 'task_run_id' => 'task_runs', 'user_id' => 'users', 'build_mac_id' => 'build_macs'];

            foreach ($keys as $column => $parent) {
                if (! $foreignKeyColumns->contains([$column])) {
                    $table->foreign($column)->references('id')->on($parent)->nullOnDelete();
                }
            }
        });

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
