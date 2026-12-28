<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ask_pictures', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ask_message_id')->constrained()->cascadeOnDelete();
            $table->boolean('is_drawing');
            $table->text('title');
            $table->unsignedInteger('width');
            $table->unsignedInteger('height');
            // Encrypted, as the text of the question is. It goes with its question.
            $table->longText('body');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ask_pictures');
    }
};
