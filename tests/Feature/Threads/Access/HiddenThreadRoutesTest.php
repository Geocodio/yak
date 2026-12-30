<?php

use App\Channels\GitHub\AppService;
use App\Enums\ThreadVisibility;
use App\Models\Thread;
use App\Models\ThreadDiff;
use App\Models\ThreadDiffFile;
use App\Models\User;
use App\Services\Threads\ThreadEventWindow;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Once;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\VisibilityRoutes;
use Tests\Support\VisibilityWorld;

/** Routes that one app start serves in one test. */
const ACCESS_SWEEP_CHUNK = 8;

/** Routes that look the thread up past the visibility scope and then ask who may see it, so a hidden one costs more queries. */
const ACCESS_SWEEP_LOOKS_UP_FIRST = ['threads.terminal-sessions.store', 'pr-reviews.for-pr', 'deployments.auth-bounce'];

/** @var array<string, int> routes that refuse with another status than a missing thread once the lookup finds a hidden one */
const ACCESS_SWEEP_LOOKUP_IS_THE_CHECK = ['threads.show' => 403, 'threads.pull-requests.mark-reviewed' => 403];

beforeEach(function (): void {
    $this->withoutVite();
    Queue::fake();
    Bus::fake();
    Process::fake();
    $github = Mockery::mock(AppService::class);
    $github->shouldReceive('getPullRequest')->andReturn([]);
    $github->shouldReceive('knownAppBotLogin')->andReturn('yak-test[bot]');
    app()->instance(AppService::class, $github);
    // Production answers: a refused owner request renders a short page instead of the debug page.
    config(['app.debug' => false, 'yak.deployments.hostname_suffix' => 'test']);
    // The catch-up window lives in Redis; the sweep reads the database fallback.
    $this->mock(ThreadEventWindow::class, fn ($window) => $window->shouldReceive('since')->andReturn(null));
});

dataset('route chunks', function () {
    foreach (array_chunk(VisibilityRoutes::probeNames(), ACCESS_SWEEP_CHUNK) as $index => $names) {
        yield 'chunk ' . ($index + 1) . " from {$names[0]}" => [$names];
    }
});

/**
 * One request as a fresh visitor, with everything it wrote rolled back, so the next request meets the same world.
 *
 * @param  array{method: string, uri: string, payload: array<string, mixed>}  $probe
 * @return array{0: TestResponse, 1: int} the answer and the number of database queries it took
 */
function accessSweepSend($test, User $user, array $probe, string $uri): array
{
    Auth::forgetGuards();
    app()->forgetScopedInstances();
    Once::flush();
    Cache::flush();
    $test->flushSession();
    $visitor = $user->fresh();

    DB::beginTransaction();
    DB::flushQueryLog();
    DB::enableQueryLog();

    try {
        $response = $test->actingAs($visitor)->call($probe['method'], $uri, $probe['payload']);

        return [$response, count(DB::getQueryLog())];
    } finally {
        DB::disableQueryLog();
        DB::rollBack();
        request()->route()?->flushController();
    }
}

it('puts every route in exactly one chunk', function (): void {
    $probed = array_keys(VisibilityRoutes::probes(VisibilityWorld::build()));

    expect(array_merge(...array_chunk(VisibilityRoutes::probeNames(), ACCESS_SWEEP_CHUNK)))->toBe($probed);
});

it('answers a stranger on a hidden thread exactly like a missing id', function (array $names): void {
    $world = VisibilityWorld::build();
    $probes = VisibilityRoutes::probes($world);
    $normalise = fn (?string $text): string => str_replace(
        [(string) $world->missingId, 'zzzzzzzz', $world->thread->public_id, $world->child->public_id, $world->task->public_id, $world->deployment->public_id, (string) $world->thread->id, (string) $world->task->id, (string) $world->deployment->id, (string) $world->attachment->id, (string) $world->prReview->pr_number, urlencode(VisibilityWorld::HOSTNAME), 'missing-preview.test', VisibilityWorld::HOSTNAME],
        '#',
        (string) $text,
    );
    $wrong = [];

    // These four tell a signed-in person that the private thread exists; AccessRequestTest and UnavailableFileLinkTest cover what they reveal.
    foreach (array_diff($names, ['threads.show', 'tasks.show', 'artifacts.show', 'artifacts.viewer']) as $name) {
        $probe = $probes[$name];

        foreach (['other', 'admin'] as $stranger) {
            [$missing, $missingQueries] = accessSweepSend($this, $world->{$stranger}, $probe, $probe['missingUri']);
            [$hidden, $hiddenQueries] = accessSweepSend($this, $world->{$stranger}, $probe, $probe['uri']);
            $differences = array_filter([
                'status' => $hidden->getStatusCode() === $missing->getStatusCode() ? null : "{$hidden->getStatusCode()}, missing {$missing->getStatusCode()}",
                'content type' => $hidden->headers->get('Content-Type') === $missing->headers->get('Content-Type') ? null : $hidden->headers->get('Content-Type'),
                'location' => $normalise($hidden->headers->get('Location')) === $normalise($missing->headers->get('Location')) ? null : $hidden->headers->get('Location'),
                'body' => $normalise(withoutPageAddress($hidden->getContent())) === $normalise(withoutPageAddress($missing->getContent())) ? null : 'differs',
                // A hidden id must stop where a missing one stops, also on a route whose sub-resource does not exist.
                'queries' => $hiddenQueries === $missingQueries || in_array($name, ACCESS_SWEEP_LOOKS_UP_FIRST, true) ? null : "{$hiddenQueries}, missing {$missingQueries}",
            ]);
            // A PR review URL carries the repo slug itself, so the slug is the request, not a leak.
            $secrets = [VisibilityWorld::TITLE, VisibilityWorld::BRANCH, ...(str_contains($probe['uri'], VisibilityWorld::REPO) ? [] : [VisibilityWorld::REPO])];
            foreach ($secrets as $secret) {
                if (str_contains((string) $hidden->getContent(), $secret)) {
                    $differences["leaks {$secret}"] = true;
                }
            }

            if ($differences !== []) {
                $wrong["{$name} as {$stranger}"] = $differences;
            }
        }
    }

    expect($wrong)->toBe([]);
})->with('route chunks');

it('lets the owner of a private thread and a teammate on a team thread through', function (array $names): void {
    $world = VisibilityWorld::build();
    $probes = VisibilityRoutes::probes($world);
    $wrong = [];

    foreach (['owner' => ThreadVisibility::Private, 'other' => ThreadVisibility::Team] as $person => $visibility) {
        $world->thread->forceFill(['visibility' => $visibility])->saveQuietly();

        foreach ($names as $name) {
            $probe = $probes[$name];
            $status = accessSweepSend($this, $world->{$person}, $probe, $probe['uri'])[0]->getStatusCode();
            $expected = $probe['ownerStatus'] ?? null;
            // A diff file and an event exist in this world, so reading them succeeds.
            $expected ??= in_array($name, ['threads.diff.files.show', 'threads.events.show'], true) ? 200 : null;

            if ($expected === null ? $status === 404 || $status >= 500 : $status !== $expected) {
                $wrong["{$name} as {$person}"] = $status;
            }
        }
    }

    expect($wrong)->toBe([]);
})->with('route chunks');

it('does not serve a diff file that belongs to another thread', function (): void {
    $world = VisibilityWorld::build();
    $otherDiff = ThreadDiff::factory()->create(['thread_id' => $world->child->id, 'files_count' => 1]);
    $foreignFile = ThreadDiffFile::factory()->create(['thread_diff_id' => $otherDiff->id]);

    $this->actingAs($world->owner)->get("/threads/{$world->thread->public_id}/diff/files/{$foreignFile->id}")->assertNotFound();
});

/** Every route parameter that names a thread now finds it, whoever asks: what is left is the check behind the lookup. */
function accessSweepFindsHiddenThreads(): void
{
    foreach (['thread', 'child'] as $parameter) {
        Route::bind($parameter, fn (string $value): Thread => Thread::withoutGlobalScopes()->where('public_id', $value)->firstOrFail());
    }
}

it('refuses a stranger behind the lookup of a hidden thread', function (array $names): void {
    $world = VisibilityWorld::build();
    $probes = VisibilityRoutes::probes($world);
    accessSweepFindsHiddenThreads();
    $answers = [];

    $behindLookup = array_filter($names, fn (string $name): bool => Str::contains($probes[$name]['uri'], [$world->thread->public_id, $world->child->public_id]));

    foreach ($behindLookup as $name) {
        $status = accessSweepSend($this, $world->other, $probes[$name], $probes[$name]['uri'])[0]->getStatusCode();

        if ($status !== 404) {
            $answers[$name] = $status;
        }
    }

    expect($answers)->toBe(array_intersect_key(ACCESS_SWEEP_LOOKUP_IS_THE_CHECK, $answers));
})->with('route chunks');
