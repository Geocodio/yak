<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('claude_account_routes', function (Blueprint $table): void {
            $table->id();
            $table->string('repo');
            $table->string('work', 32);
            $table->foreignId('claude_account_id')->constrained('claude_accounts')->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['repo', 'work']);
        });

        foreach (DB::table('repositories')->whereNotNull('unattended_claude_account_id')->get(['slug', 'unattended_claude_account_id']) as $repository) {
            foreach (['reviews', 'observations', 'setup'] as $work) {
                DB::table('claude_account_routes')->insert([
                    'repo' => $repository->slug,
                    'work' => $work,
                    'claude_account_id' => $repository->unattended_claude_account_id,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('claude_account_routes');
    }
};
