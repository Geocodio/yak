<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Sandboxes can run on more than one server. A missing server means the main one, `local`.
     *
     * Each step checks first, so a run that was cut off part-way can run again.
     */
    public function up(): void
    {
        if (! Schema::hasTable('sandbox_servers')) {
            Schema::create('sandbox_servers', function (Blueprint $table): void {
                $table->id();
                $table->string('name', 32)->unique();
                $table->string('state', 16)->default('active');
                $table->unsignedInteger('awake_cap')->nullable();
                $table->unsignedInteger('review_cap')->nullable();
                $table->boolean('accepts_threads')->default(false);
                $table->boolean('accepts_reviews')->default(true);
                $table->timestamp('unreachable_since')->nullable();
                $table->timestamps();
            });
        }

        DB::table('sandbox_servers')->insertOrIgnore([
            'name' => 'local',
            'accepts_threads' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        foreach (['tasks', 'sandbox_warmups'] as $name) {
            if (! Schema::hasColumn($name, 'sandbox_host')) {
                Schema::table($name, function (Blueprint $table): void {
                    $table->string('sandbox_host', 32)->nullable();
                });
            }
        }
        foreach (['capacity_samples', 'sandbox_evictions'] as $name) {
            if (! Schema::hasColumn($name, 'server')) {
                Schema::table($name, function (Blueprint $table): void {
                    $table->string('server', 32)->default('local');
                });
            }
        }

        if (! Schema::hasIndex('threads', ['sandbox_host', 'sandbox_state'])) {
            Schema::table('threads', function (Blueprint $table): void {
                $table->index(['sandbox_host', 'sandbox_state']);
            });
        }

        DB::table('threads')->whereNotNull('sandbox_host')->where('sandbox_host', '!=', 'local')->update(['sandbox_host' => 'local']);
    }

    public function down(): void
    {
        if (Schema::hasIndex('threads', ['sandbox_host', 'sandbox_state'])) {
            Schema::table('threads', function (Blueprint $table): void {
                $table->dropIndex(['sandbox_host', 'sandbox_state']);
            });
        }
        foreach (['capacity_samples', 'sandbox_evictions'] as $name) {
            if (Schema::hasColumn($name, 'server')) {
                Schema::table($name, function (Blueprint $table): void {
                    $table->dropColumn('server');
                });
            }
        }
        foreach (['tasks', 'sandbox_warmups'] as $name) {
            if (Schema::hasColumn($name, 'sandbox_host')) {
                Schema::table($name, function (Blueprint $table): void {
                    $table->dropColumn('sandbox_host');
                });
            }
        }
        Schema::dropIfExists('sandbox_servers');
    }
};
