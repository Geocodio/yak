<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('thread_list_views', function (Blueprint $table) {
            $table->id();
            // A shared view belongs to the team: it outlives the account of the person who made it.
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name', 60);
            $table->string('filter', 32);
            $table->json('sources');
            $table->json('starters');
            $table->json('repos');
            $table->boolean('is_shared')->default(false);
            $table->timestamps();

            $table->index(['is_shared']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('thread_list_views');
    }
};
