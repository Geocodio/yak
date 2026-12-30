<?php

use App\DataTransferObjects\PreviewWakeOutcome;
use App\Jobs\CaptureAppNoteScreenshotJob;
use App\Models\Repository;
use App\Models\ThreadNote;
use App\Services\PreviewAccess;
use App\Services\Threads\Preview\ThreadPreviewHosts;
use App\Services\Threads\Preview\ThreadPreviewWaker;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;
use Tests\Support\VisibilityWorld;

require_once __DIR__ . '/NoteTestHelpers.php';

it('off: the thread page has no app notes prop and no extra query, and notes and the repository setting are refused', function () {
    Queue::fake([CaptureAppNoteScreenshotJob::class]);
    [$thread, $priya] = appNotesWorld();
    $this->actingAs($priya);
    $repository = Repository::factory()->create(['slug' => $thread->repo, 'deployments_enabled' => true]);
    $page = function (bool $installSetting) use ($thread): array {
        config(['yak.threads.app_notes' => $installSetting]);
        $keys = [];
        [, $queries] = countingQueries(function () use ($thread, &$keys): void {
            $this->get(route('threads.show', $thread))->assertOk()->assertInertia(function (AssertableInertia $page) use (&$keys): void {
                $keys = array_keys($page->toArray()['props']);
            });
        });

        return [$keys, $queries];
    };

    $page(true);
    [$onKeys, $onQueries] = $page(true);
    [$offKeys, $offQueries] = $page(false);

    expect($onKeys)->toContain('appNotes')
        ->and($offKeys)->not->toContain('appNotes')
        ->and($onQueries - $offQueries)->toBe(1);

    postNote($thread, $priya, appNotePayload())->assertUnprocessable()->assertJsonValidationErrors('surface');
    $this->get(route('repos.settings.show', ['repository' => $repository, 'section' => 'previews']))
        ->assertInertia(fn (AssertableInertia $page) => $page->missing('repository.previewNotesPolicyRewriteEnabled'));

    expect(ThreadNote::query()->count())->toBe(0);
    Queue::assertNothingPushed();
});

it('off: the wake answer carries only the three upstream headers, even where the repository allows the rewrite', function () {
    config(['yak.deployments.hostname_suffix' => 'yak.example.com', 'yak.deployments.internal.ingress_ip_cidr' => '0.0.0.0/0', 'app.url' => 'https://yak.example.com', 'yak.threads.app_notes' => false]);
    $world = VisibilityWorld::build();
    $host = app(ThreadPreviewHosts::class)->hostnameFor($world->thread);
    $this->mock(ThreadPreviewWaker::class)->shouldReceive('requestWake')->andReturn(PreviewWakeOutcome::ready('10.0.0.7', 3000));
    Repository::query()->update(['preview_notes_policy_rewrite_enabled' => true]);

    $response = $this->withHeaders(['X-Forwarded-Host' => $host, 'X-Forwarded-Uri' => '/'])
        ->withUnencryptedCookie(PreviewAccess::COOKIE_NAME, previewCookie($host, $world->owner->id))
        ->get('/internal/threads/preview/wake')->assertOk();

    $custom = collect($response->headers->keys())->filter(fn (string $name): bool => str_starts_with($name, 'x-upstream-') || str_starts_with($name, 'x-yak-'))->sort()->values()->all();

    expect($custom)->toBe(['x-upstream-host', 'x-upstream-port', 'x-yak-thread-id']);
});
