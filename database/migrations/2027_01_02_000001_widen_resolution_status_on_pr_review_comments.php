<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The status was an enum of fixed, still_outstanding, untouched and withdrawn. A finding the person answered with
 * "don't fix" is `wont_fix`, so the column becomes a string.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pr_review_comments', function (Blueprint $table): void {
            $table->string('resolution_status', 24)->nullable()->change();
        });
    }

    /**
     * The old enum has no `wont_fix`, so those rows go back to `still_outstanding` (not fixed), and any other value the
     * enum does not know is cleared, before the column narrows.
     */
    public function down(): void
    {
        $enumValues = ['fixed', 'still_outstanding', 'untouched', 'withdrawn'];
        DB::table('pr_review_comments')->where('resolution_status', 'wont_fix')->update(['resolution_status' => 'still_outstanding']);
        DB::table('pr_review_comments')->whereNotNull('resolution_status')->whereNotIn('resolution_status', $enumValues)->update(['resolution_status' => null]);

        Schema::table('pr_review_comments', function (Blueprint $table) use ($enumValues): void {
            $table->enum('resolution_status', $enumValues)->nullable()->change();
        });
    }
};
