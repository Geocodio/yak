<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sandbox_template_copies', function (Blueprint $table): void {
            $table->id();
            $table->string('server', 32);
            // A row outlives its repository: the container on the server still has to be deleted.
            $table->foreignId('repository_id')->nullable()->constrained()->nullOnDelete();
            $table->string('source');
            $table->string('version', 64);
            $table->string('container', 63);
            $table->string('status', 16);
            $table->text('error')->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('last_attempt_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('ready_at')->nullable();
            $table->timestamp('replaced_at')->nullable();
            $table->timestamps();

            $table->unique(['server', 'container']);
            $table->index(['server', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sandbox_template_copies');
    }
};
