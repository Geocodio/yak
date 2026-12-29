<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A merge of a pull request that no thread holds has no `thread_repositories` row: it names the repository and number.
     */
    public function up(): void
    {
        Schema::table('armed_merges', function (Blueprint $table) {
            $table->unsignedBigInteger('thread_repository_id')->nullable()->change();
            $table->string('repo')->nullable();
            $table->unsignedInteger('pull_request_number')->nullable();
        });
    }

    public function down(): void
    {
        DB::table('armed_merges')->whereNull('thread_repository_id')->delete();

        Schema::table('armed_merges', function (Blueprint $table) {
            $table->dropColumn(['repo', 'pull_request_number']);
            $table->unsignedBigInteger('thread_repository_id')->nullable(false)->change();
        });
    }
};
