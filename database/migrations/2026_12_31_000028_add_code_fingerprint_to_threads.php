<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('threads', 'code_fingerprint')) {
            return;
        }

        Schema::table('threads', function (Blueprint $table): void {
            $table->char('code_fingerprint', 64)->nullable();
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('threads', 'code_fingerprint')) {
            Schema::table('threads', function (Blueprint $table): void {
                $table->dropColumn('code_fingerprint');
            });
        }
    }
};
