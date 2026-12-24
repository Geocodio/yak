<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('threads', function (Blueprint $table) {
            $table->boolean('is_idea')->default(false)->index();
            $table->dateTime('idea_let_go_at')->nullable();
            // Set while the idea rests, and after its day came until somebody opens it or writes in it.
            $table->dateTime('idea_rested_at')->nullable()->index();
            $table->foreignId('idea_rested_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            // The day the person picked, and the moment that day starts in their time zone. Both are null for a rest without a day.
            $table->date('idea_rests_until')->nullable();
            $table->dateTime('idea_wakes_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('threads', function (Blueprint $table) {
            $table->dropConstrainedForeignId('idea_rested_by_user_id');
            $table->dropIndex(['is_idea']);
            $table->dropIndex(['idea_rested_at']);
            $table->dropColumn(['is_idea', 'idea_let_go_at', 'idea_rested_at', 'idea_rests_until', 'idea_wakes_at']);
        });
    }
};
