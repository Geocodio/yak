<?php

use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use App\Services\CoOwner\GitHubWriteAccess;
use App\Services\Remote\RemoteRead;
use Illuminate\Support\Facades\Http;

/**
 * @return array{0: Thread, 1: User}
 */
function holdWorld(string $access = 'write'): array
{
    Http::preventStrayRequests();
    $repository = Repository::factory()->create();
    $dana = User::factory()->create(['github_id' => 501, 'name' => 'Dana Scully']);
    $thread = Thread::factory()->create(['repo' => $repository->slug, 'owner_user_id' => $dana->id, 'created_by_user_id' => $dana->id]);
    RemoteRead::put(GitHubWriteAccess::readKey($repository, $dana), $access);

    return [$thread, $dana];
}
