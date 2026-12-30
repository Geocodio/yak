<?php

use App\Enums\RepositorySetupStatus;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\PublicRepos\RepositoryMix;
use App\Services\Threads\RefreshTriggers;
use App\Services\Threads\Repos\ExtraRepositorySetup;

function buildCredentialThread(bool $isPublic): Thread
{
    $repository = $isPublic
        ? Repository::factory()->public()->create(['slug' => 'acme/credentials', 'build_credentials' => ['NPM_TOKEN' => 'sekret-value']])
        : Repository::factory()->create(['slug' => 'acme/credentials', 'build_credentials' => ['NPM_TOKEN' => 'sekret-value']]);

    return Thread::factory()->create(['repo' => $repository->slug]);
}

it('gives a limited thread no build credentials for a refresh, but still knows them for masking', function (bool $isPublic, array $environment): void {
    $thread = buildCredentialThread($isPublic);

    expect(app(RefreshTriggers::class)->buildEnvironment($thread))->toBe($environment)
        ->and(app(RefreshTriggers::class)->storedCredentials($thread))->toBe(['NPM_TOKEN' => 'sekret-value']);
})->with([
    'limited' => [true, []],
    'not limited' => [false, ['NPM_TOKEN' => 'sekret-value']],
]);

it('exports no build credentials in the setup of an extra repository of a limited thread', function (bool $isPublic, bool $exports): void {
    $thread = buildCredentialThread($isPublic);
    $row = ThreadRepository::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/credentials', 'sandbox_path' => '/home/yak/extras/credentials']);
    $setup = app(ExtraRepositorySetup::class);

    $body = (new ReflectionMethod($setup, 'setupBody'))->invoke($setup, $thread, $row, ['hasSetup' => true, 'commands' => [], 'head' => 'abc']);
    $secrets = (new ReflectionMethod($setup, 'secretsFor'))->invoke($setup, $row);

    expect(str_contains($body, 'sekret-value'))->toBe($exports)
        ->and($secrets)->toBe(['sekret-value']);
})->with([
    'limited' => [true, false],
    'not limited' => [false, true],
]);

it('sets up no extra repository in a limited thread and runs nothing for it', function (): void {
    $thread = buildCredentialThread(true);
    $row = ThreadRepository::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/credentials']);

    $results = app(ExtraRepositorySetup::class)->setUpAll($thread, collect([$row]));

    expect($results[0]->status)->toBe(RepositorySetupStatus::Failed)
        ->and($row->fresh()->setup_error)->toBe(RepositoryMix::LIMITED_THREAD_HAS_NO_EXTRAS)
        ->and(app(SandboxManager::class)->calls)->toBe([]);
});
