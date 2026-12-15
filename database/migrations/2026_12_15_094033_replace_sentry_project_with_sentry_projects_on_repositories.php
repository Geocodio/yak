<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('repositories', function (Blueprint $table): void {
            $table->json('sentry_projects')->nullable()->after('sentry_project');
        });

        DB::table('repositories')->whereNotNull('sentry_project')->where('sentry_project', '!=', '')
            ->get(['id', 'sentry_project'])
            ->each(fn (object $row) => DB::table('repositories')->where('id', $row->id)->update([
                'sentry_projects' => json_encode([$row->sentry_project]),
            ]));

        Schema::table('repositories', function (Blueprint $table): void {
            $table->dropColumn('sentry_project');
        });
    }

    public function down(): void
    {
        Schema::table('repositories', function (Blueprint $table): void {
            $table->string('sentry_project')->nullable()->after('sentry_projects');
        });

        DB::table('repositories')->whereNotNull('sentry_projects')
            ->get(['id', 'sentry_projects'])
            ->each(function (object $row): void {
                $first = json_decode($row->sentry_projects, true)[0] ?? null;

                if (is_string($first) && $first !== '') {
                    DB::table('repositories')->where('id', $row->id)->update(['sentry_project' => $first]);
                }
            });

        Schema::table('repositories', function (Blueprint $table): void {
            $table->dropColumn('sentry_projects');
        });
    }
};
