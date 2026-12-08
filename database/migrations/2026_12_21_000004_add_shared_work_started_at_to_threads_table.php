<?php

use App\Support\Backfills\BackfillThreadParticipants;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('threads', 'shared_work_started_at')) {
            Schema::table('threads', function (Blueprint $table) {
                $table->timestamp('shared_work_started_at')->nullable();
            });
        }

        (new BackfillThreadParticipants)->run();
    }

    public function down(): void
    {
        Schema::table('threads', function (Blueprint $table) {
            $table->dropColumn('shared_work_started_at');
        });
    }
};
