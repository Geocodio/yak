<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('threads', 'sandbox_deleted_unchecked_reason')) {
            Schema::table('threads', function (Blueprint $table): void {
                $table->text('sandbox_deleted_unchecked_reason')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('threads', 'sandbox_deleted_unchecked_reason')) {
            Schema::table('threads', function (Blueprint $table): void {
                $table->dropColumn('sandbox_deleted_unchecked_reason');
            });
        }
    }
};
