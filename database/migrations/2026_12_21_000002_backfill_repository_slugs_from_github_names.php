<?php

use App\Actions\Repositories\RenameRepositorySlug;
use App\Models\Repository;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        $rename = app(RenameRepositorySlug::class);

        Repository::query()
            ->where('slug', 'like', '%/%')
            ->whereNotNull('github_full_name')
            ->where('github_full_name', '!=', '')
            ->get()
            ->filter(fn (Repository $repository): bool => strcasecmp($repository->slug, $repository->github_full_name) !== 0)
            ->each(fn (Repository $repository): bool => $rename->handle($repository, $repository->github_full_name));
    }
};
