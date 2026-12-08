<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('thread_decisions', 'withdrawn_by_user_id')) {
            Schema::table('thread_decisions', function (Blueprint $table) {
                $table->foreignId('withdrawn_by_user_id')->nullable()->after('picked_at')->constrained('users')->nullOnDelete();
                $table->timestamp('withdrawn_at')->nullable()->after('withdrawn_by_user_id');
            });
        }
    }

    public function down(): void
    {
        Schema::table('thread_decisions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('withdrawn_by_user_id');
            $table->dropColumn('withdrawn_at');
        });
    }
};
