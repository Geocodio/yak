<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('task_attachments', function (Blueprint $table) {
            // The note a file was attached to. No foreign key: Undo puts a removed note back under its old id.
            $table->unsignedBigInteger('thread_note_id')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('task_attachments', function (Blueprint $table) {
            $table->dropIndex(['thread_note_id']);
            $table->dropColumn('thread_note_id');
        });
    }
};
