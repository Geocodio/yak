<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Datasets that exist before this runs were fetched by hand by an operator, so they count as
     * enabled and approved. Every step checks what exists, so a run that stopped half way finishes on the next run.
     */
    public function up(): void
    {
        $this->makeSourceColumnsNullable();

        $columns = [
            'command' => fn (Blueprint $table) => $table->text('command')->nullable(),
            'version_file' => fn (Blueprint $table) => $table->string('version_file')->nullable(),
            'secret_names' => fn (Blueprint $table) => $table->json('secret_names')->nullable(),
            'check_every_hours' => fn (Blueprint $table) => $table->unsignedSmallInteger('check_every_hours')->default(24),
            'enabled_at' => fn (Blueprint $table) => $table->timestamp('enabled_at')->nullable(),
            'enabled_by_user_id' => fn (Blueprint $table) => $table->foreignId('enabled_by_user_id')->nullable()->constrained('users')->nullOnDelete(),
            'approved_secret_names' => fn (Blueprint $table) => $table->json('approved_secret_names')->nullable(),
            'checked_at' => fn (Blueprint $table) => $table->timestamp('checked_at')->nullable(),
            'next_check_at' => fn (Blueprint $table) => $table->timestamp('next_check_at')->nullable(),
            'failed_attempts' => fn (Blueprint $table) => $table->unsignedSmallInteger('failed_attempts')->default(0),
            'pause_reason' => fn (Blueprint $table) => $table->string('pause_reason')->nullable(),
            'admins_notified_at' => fn (Blueprint $table) => $table->timestamp('admins_notified_at')->nullable(),
        ];

        foreach ($columns as $column => $add) {
            if (! Schema::hasColumn('datasets', $column)) {
                Schema::table('datasets', $add);
            }
        }

        // A row with no enabled_at, secret_names and approved_secret_names that still has a source prefix
        // predates this migration. Code that creates or syncs a row always writes secret_names, so a row
        // that was declared but not approved is never mistaken for one.
        $rows = DB::table('datasets')
            ->whereNull('enabled_at')->whereNull('secret_names')->whereNull('approved_secret_names')
            ->whereNotNull('source_prefix')
            ->get(['id', 'source_prefix', 'declared_size_gb', 'size_cap_gb', 'created_at']);

        foreach ($rows as $row) {
            $names = json_encode(["S3 store ({$row->source_prefix})"], JSON_UNESCAPED_SLASHES);

            DB::table('datasets')->where('id', $row->id)->update([
                'enabled_at' => $row->created_at ?? now(),
                'secret_names' => $names,
                'approved_secret_names' => $names,
                'size_cap_gb' => $row->size_cap_gb ?? $row->declared_size_gb,
            ]);
        }

        if (! Schema::hasColumn('datasets', 'used_login_at')) {
            Schema::table('datasets', fn (Blueprint $table) => $table->timestamp('used_login_at')->nullable());
        }

        // Files fetched with a login stay in the volume. A row came from the store with a login when it has login
        // names or the S3 source. This runs on every pass, so a run that stopped after the column was added still marks them.
        DB::table('datasets')->whereNull('used_login_at')->get(['id', 'source_prefix', 'secret_names'])
            ->filter(fn (object $row): bool => ($row->source_prefix ?? '') !== '' || (json_decode((string) $row->secret_names, true) ?: []) !== [])
            ->each(fn (object $row) => DB::table('datasets')->where('id', $row->id)->update(['used_login_at' => now()]));

        foreach (['settled_at' => fn (Blueprint $table) => $table->timestamp('settled_at')->nullable(), 'mount_path' => fn (Blueprint $table) => $table->string('mount_path', 200)->nullable()] as $column => $add) {
            if (! Schema::hasColumn('dataset_clones', $column)) {
                Schema::table('dataset_clones', $add);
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

        foreach (['fingerprint' => fn (Blueprint $table) => $table->string('fingerprint', 64)->nullable(), 'snapshot_name' => fn (Blueprint $table) => $table->string('snapshot_name', 32)->nullable()] as $column => $add) {
            if (! Schema::hasColumn('dataset_updates', $column)) {
                Schema::table('dataset_updates', $add);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('dataset_updates');

        foreach (['settled_at', 'mount_path'] as $column) {
            if (Schema::hasColumn('dataset_clones', $column)) {
                Schema::table('dataset_clones', fn (Blueprint $table) => $table->dropColumn($column));
            }
        }

        if (Schema::hasColumn('datasets', 'used_login_at')) {
            Schema::table('datasets', fn (Blueprint $table) => $table->dropColumn('used_login_at'));
        }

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

    private function makeSourceColumnsNullable(): void
    {
        $isNullable = fn (string $column): bool => collect(Schema::getColumns('datasets'))->firstWhere('name', $column)['nullable'];

        if (! $isNullable('source_prefix') || ! $isNullable('version_key')) {
            Schema::table('datasets', function (Blueprint $table): void {
                $table->string('source_prefix', 500)->nullable()->change();
                $table->string('version_key', 500)->nullable()->change();
            });
        }
    }
};
