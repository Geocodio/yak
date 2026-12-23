<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('repository_people', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('repository_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('github_id');
            $table->string('permission', 16);
            $table->timestamps();

            $table->unique(['repository_id', 'github_id']);
            $table->index('github_id');
        });

        Schema::table('repositories', function (Blueprint $table): void {
            $table->timestamp('people_read_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('repositories', function (Blueprint $table): void {
            $table->dropColumn('people_read_at');
        });

        Schema::dropIfExists('repository_people');
    }
};
