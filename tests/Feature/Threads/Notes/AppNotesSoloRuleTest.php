<?php

use App\DataTransferObjects\PreviewWakeOutcome;
use App\Jobs\CaptureAppNoteScreenshotJob;
use App\Models\Repository;
use App\Models\ThreadNote;
use App\Services\PreviewAccess;
use App\Services\Threads\Preview\ThreadPreviewHosts;
use App\Services\Threads\Preview\ThreadPreviewWaker;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;
use Tests\Support\VisibilityWorld;

require_once __DIR__ . '/NoteTestHelpers.php';

it('off: the thread page, the wake answer, the notes route and the repository page are as today', function () {
    [$thread, $priya] = appNotesWorld();
    $this->actingAs($priya);
    Repository::factory()->create(['slug' => $thread->repo, 'deployments_enabled' => true]);

    $pageQueries = function (bool $installSetting) use ($thread, &$keys): int {
        config(['yak.threads.app_notes' => $installSetting]);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->get(route('threads.show', $thread))->assertOk()->assertInertia(function (AssertableInertia $page) use (&$keys): void {
            $keys = array_keys($page->toArray()['props']);
        });

        return count(DB::getQueryLog());
    };

    $pageQueries(false);
    $on = $pageQueries(true);
    $onKeys = $keys;
    $off = $pageQueries(false);

    expect($on - $off)->toBe(1)
        ->and($onKeys)->toContain('appNotes')
        ->and($keys)->not->toContain('appNotes');

    postNote($thread, $priya, appNotePayload())->assertUnprocessable()->assertJsonValidationErrors('surface');

    $this->get(route('repos.settings.show', ['repository' => Repository::query()->where('slug', $thread->repo)->firstOrFail(), 'section' => 'previews']))
        ->assertInertia(fn (AssertableInertia $page) => $page->missing('repository.previewNotesPolicyRewriteEnabled'));
});

it('off: the wake answer carries exactly the three headers it carried before', function () {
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

it('on and alone: notes on the app and nothing else', function () {
    Queue::fake([CaptureAppNoteScreenshotJob::class]);
    [$thread, $priya] = appNotesWorld();
    $participantRows = DB::table('thread_participants')->where('thread_id', $thread->id)->count();

    postNote($thread, $priya, appNotePayload())->assertCreated();

    $thread->refresh();
    $this->actingAs($priya)->getJson(route('threads.notes.index', $thread))->assertOk()->assertJsonPath('notes.0.author', null);

    expect(ThreadNote::query()->where('thread_id', $thread->id)->count())->toBe(1)
        ->and(DB::table('thread_events')->where('thread_id', $thread->id)->where('type', 'action')->count())->toBe(0)
        ->and(DB::table('thread_participants')->where('thread_id', $thread->id)->count())->toBe($participantRows)
        ->and($thread->shared_work_started_at)->toBeNull();
    Queue::assertPushed(CaptureAppNoteScreenshotJob::class, 1);
});
