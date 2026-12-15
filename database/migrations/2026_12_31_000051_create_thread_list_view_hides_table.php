<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('thread_list_view_hides', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('thread_list_view_id')->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['user_id', 'thread_list_view_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('thread_list_view_hides');
    }
};
