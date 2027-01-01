<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Expression;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What limits a file is kept per version too, so taking back a later version gives the file back to everyone who had it.
     */
    public function up(): void
    {
        $empty = new Expression("('[]')");

        Schema::table('project_files', function (Blueprint $table) use ($empty): void {
            $table->json('connection_ids')->default($empty);
        });

        Schema::table('project_file_versions', function (Blueprint $table) use ($empty): void {
            $table->json('repositories')->default($empty);
            $table->json('connection_ids')->default($empty);
        });

        DB::table('project_file_versions')->update(['repositories' => DB::raw('(select repositories from project_files where project_files.id = project_file_versions.project_file_id)')]);
    }

    public function down(): void
    {
        Schema::table('project_file_versions', function (Blueprint $table): void {
            $table->dropColumn(['repositories', 'connection_ids']);
        });

        Schema::table('project_files', function (Blueprint $table): void {
            $table->dropColumn('connection_ids');
        });
    }
};
