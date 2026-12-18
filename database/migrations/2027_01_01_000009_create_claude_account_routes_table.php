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

        // Work on an account that does not work has been running on the shared default, and without a route it goes on there.
        $repositories = DB::table('repositories')
            ->join('claude_accounts', 'claude_accounts.id', '=', 'repositories.unattended_claude_account_id')
            ->where('claude_accounts.status', 'active')
            ->where(fn ($query) => $query->whereNull('claude_accounts.expires_at')->orWhere('claude_accounts.expires_at', '>', now()))
            ->get(['repositories.slug', 'repositories.unattended_claude_account_id']);

        foreach ($repositories as $repository) {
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
