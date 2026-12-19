<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->string('writing_style')->nullable();
            $table->string('writing_style_name')->nullable();
            $table->mediumText('writing_style_text')->nullable();
            $table->timestamp('writing_style_edited_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn(['writing_style', 'writing_style_name', 'writing_style_text', 'writing_style_edited_at']);
        });
    }
};
