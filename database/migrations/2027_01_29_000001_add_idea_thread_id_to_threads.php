<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('threads', function (Blueprint $table): void {
            $table->foreignId('idea_thread_id')->nullable()->constrained('threads')->nullOnDelete();
            $table->string('idea_request')->nullable();
            $table->unsignedInteger('idea_request_version')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('threads', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('idea_thread_id');
            $table->dropColumn(['idea_request', 'idea_request_version']);
        });
    }
};
