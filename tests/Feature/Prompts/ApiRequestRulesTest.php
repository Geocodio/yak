<?php

use App\DataTransferObjects\PreviewManifest;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\YakTask;
use App\Prompts\ApiRequestRules;
use App\Services\Threads\Preview\ThreadPreviewDevServer;
use App\YakPromptBuilder;

require_once __DIR__ . '/../../Support/ThreadPreviewHelpers.php';
require_once __DIR__ . '/../../Support/ApiRequestHelpers.php';

function promptOf(Thread $thread): string
{
    $task = YakTask::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/app']);

    return YakPromptBuilder::threadSystemPrompt($task, $thread);
}

it('puts the API rules in the prompt when the manifest has an api block', function (): void {
    $prompt = promptOf(apiThread());

    expect($prompt)->toContain('API REQUESTS:')
        ->and($prompt)->toContain('Before your first edit of an API change, send the requests that cover it')
        ->and($prompt)->toContain('After your last edit of a turn that changed the API, restart the app if it does not reload')
        ->and($prompt)->toContain('the new behavior, the unchanged case and one refusal')
        ->and($prompt)->toContain('Name each request by the behavior it shows')
        ->and($prompt)->toContain('keep: false')
        ->and($prompt)->toContain('Never put response bodies or headers in a pull request');

    expect(ApiRequestRules::text(apiThread()))->not->toContain('—');
});

it('leaves the prompt as it was when the manifest has no api block', function (): void {
    $thread = previewSandboxThread();
    app(ThreadPreviewDevServer::class)->cacheManifest($thread, PreviewManifest::fromArray(['port' => 3000]));

    expect(promptOf($thread))->not->toContain('API REQUESTS:');
});

it('adds nothing when no manifest was read', function (): void {
    $thread = previewSandboxThread();

    expect(promptOf($thread))->not->toContain('API REQUESTS:')
        ->and(ApiRequestRules::text($thread))->toBeNull();
});

it('reads the stored settings of the repository before a preview read the manifest', function (): void {
    Repository::factory()->create(['slug' => 'acme/stored', 'preview_manifest' => ['port' => 3000, 'api' => ['test_keys' => []]]]);
    $thread = previewSandboxThread(['repo' => 'acme/stored']);

    expect(ApiRequestRules::text($thread))->toStartWith('API REQUESTS:');
});

it('adds nothing to a thread limited to the tools of a public repo', function (): void {
    $repository = Repository::factory()->public()->create(['slug' => 'acme/open']);
    $thread = previewSandboxThread(['repo' => $repository->slug]);
    app(ThreadPreviewDevServer::class)->cacheManifest($thread, PreviewManifest::fromArray(['port' => 3000, 'api' => ['test_keys' => []]]));

    expect($thread->hasPublicRepoLimits())->toBeTrue()
        ->and(ApiRequestRules::text($thread))->toBeNull();
});
