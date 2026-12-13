<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('threads', 'taken_over_by_user_id')) {
            Schema::table('threads', function (Blueprint $table): void {
                $table->foreignId('taken_over_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('threads', 'taken_over_by_user_id')) {
            Schema::table('threads', function (Blueprint $table): void {
                $table->dropConstrainedForeignId('taken_over_by_user_id');
            });
        }
    }
};
