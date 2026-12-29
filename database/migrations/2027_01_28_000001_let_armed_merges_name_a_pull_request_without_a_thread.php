<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A merge names its pull request by repository and number: one that no thread holds has no `thread_repositories` row,
     * and a merge that another thread asked for goes on when the thread that held the pull request is deleted.
     */
    public function up(): void
    {
        Schema::table('armed_merges', function (Blueprint $table) {
            $table->dropForeign(['thread_repository_id']);
        });

        Schema::table('armed_merges', function (Blueprint $table) {
            $table->unsignedBigInteger('thread_repository_id')->nullable()->change();
            $table->string('repo')->nullable();
            $table->unsignedInteger('pull_request_number')->nullable();
            $table->foreign('thread_repository_id')->references('id')->on('thread_repositories')->nullOnDelete();
        });

        DB::table('armed_merges')->update([
            'repo' => DB::raw('(select repo from thread_repositories where thread_repositories.id = armed_merges.thread_repository_id)'),
            'pull_request_number' => DB::raw('(select pull_request_number from thread_repositories where thread_repositories.id = armed_merges.thread_repository_id)'),
        ]);
    }

    public function down(): void
    {
        DB::table('armed_merges')->whereNull('thread_repository_id')->delete();

        Schema::table('armed_merges', function (Blueprint $table) {
            $table->dropForeign(['thread_repository_id']);
        });

        Schema::table('armed_merges', function (Blueprint $table) {
            $table->dropColumn(['repo', 'pull_request_number']);
            $table->unsignedBigInteger('thread_repository_id')->nullable(false)->change();
            $table->foreign('thread_repository_id')->references('id')->on('thread_repositories')->cascadeOnDelete();
        });
    }
};
