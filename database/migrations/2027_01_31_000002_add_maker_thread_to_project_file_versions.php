<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('project_file_versions', function (Blueprint $table) {
            $table->foreignId('maker_thread_id')->nullable()->after('thread_id')->constrained('threads')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('project_file_versions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('maker_thread_id');
        });
    }
};
