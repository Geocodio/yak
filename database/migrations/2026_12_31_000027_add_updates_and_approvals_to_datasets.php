<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Datasets that exist before this runs were fetched by hand by an operator, so they count as
     * enabled and approved. The backfill only runs when the columns are added, never on a second run.
     */
    public function up(): void
    {
        if (! Schema::hasColumn('datasets', 'command')) {
            Schema::table('datasets', function (Blueprint $table): void {
                $table->string('source_prefix', 500)->nullable()->change();
                $table->string('version_key', 500)->nullable()->change();
            });

            Schema::table('datasets', function (Blueprint $table): void {
                $table->text('command')->nullable();
                $table->string('version_file')->nullable();
                $table->json('secret_names')->nullable();
                $table->unsignedSmallInteger('check_every_hours')->default(24);
                $table->timestamp('enabled_at')->nullable();
                $table->foreignId('enabled_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->json('approved_secret_names')->nullable();
                $table->timestamp('checked_at')->nullable();
                $table->timestamp('next_check_at')->nullable();
                $table->unsignedSmallInteger('failed_attempts')->default(0);
                $table->string('pause_reason')->nullable();
                $table->timestamp('admins_notified_at')->nullable();
            });

            foreach (DB::table('datasets')->get(['id', 'source_prefix', 'declared_size_gb', 'size_cap_gb', 'created_at']) as $row) {
                $names = json_encode(["S3 store ({$row->source_prefix})"]);

                DB::table('datasets')->where('id', $row->id)->update([
                    'enabled_at' => $row->created_at,
                    'secret_names' => $names,
                    'approved_secret_names' => $names,
                    'size_cap_gb' => $row->size_cap_gb ?? $row->declared_size_gb,
                ]);
            }
        }

        if (! Schema::hasColumn('dataset_versions', 'held_versions')) {
            Schema::table('dataset_versions', function (Blueprint $table): void {
                $table->json('held_versions')->nullable();
                $table->char('fingerprint', 64)->nullable();
            });
        }

        if (! Schema::hasTable('dataset_updates')) {
            Schema::create('dataset_updates', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('dataset_id')->constrained()->cascadeOnDelete();
                $table->string('status', 16);
                $table->string('sandbox_name')->nullable();
                $table->json('wanted_versions')->nullable();
                $table->string('commit_sha')->nullable();
                $table->unsignedBigInteger('downloaded_bytes')->nullable();
                $table->text('error')->nullable();
                $table->text('output_tail')->nullable();
                $table->timestamp('started_at')->nullable();
                $table->timestamp('finished_at')->nullable();
                $table->timestamps();

                $table->index(['dataset_id', 'status']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('dataset_updates');

        if (Schema::hasColumn('dataset_versions', 'held_versions')) {
            Schema::table('dataset_versions', function (Blueprint $table): void {
                $table->dropColumn(['held_versions', 'fingerprint']);
            });
        }

        if (Schema::hasColumn('datasets', 'command')) {
            Schema::table('datasets', function (Blueprint $table): void {
                $table->dropConstrainedForeignId('enabled_by_user_id');
            });

            Schema::table('datasets', function (Blueprint $table): void {
                $table->dropColumn([
                    'command', 'version_file', 'secret_names', 'check_every_hours', 'enabled_at',
                    'approved_secret_names', 'checked_at', 'next_check_at', 'failed_attempts',
                    'pause_reason', 'admins_notified_at',
                ]);
            });

            DB::table('datasets')->whereNull('source_prefix')->update(['source_prefix' => '']);
            DB::table('datasets')->whereNull('version_key')->update(['version_key' => '']);

            Schema::table('datasets', function (Blueprint $table): void {
                $table->string('source_prefix', 500)->nullable(false)->change();
                $table->string('version_key', 500)->nullable(false)->change();
            });
        }
    }
};
