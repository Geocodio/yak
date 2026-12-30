<?php

use App\Channels\GitHub\AppService;
use App\Enums\ThreadVisibility;
use App\Models\ArmedMerge;
use App\Models\LinearOauthConnection;
use App\Models\ReviewAddressItem;
use App\Models\ReviewQuestionCard;
use App\Models\Thread;
use App\Models\ThreadAccessRequest;
use App\Models\ThreadConnectionRequest;
use App\Models\ThreadDecision;
use App\Models\ThreadDiff;
use App\Models\ThreadDiffFile;
use App\Models\ThreadLinearIssue;
use App\Models\ThreadNote;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Services\Threads\StepImages;
use App\Services\Threads\ThreadEventWindow;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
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
const ACCESS_SWEEP_LOOKUP_IS_THE_CHECK = ['threads.show' => 403];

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
    // The PR number goes before the row ids: an id of 7 would otherwise split 77.
    $normalise = fn (?string $text): string => str_replace(
        [(string) $world->missingId, 'zzzzzzzz', $world->thread->public_id, $world->child->public_id, $world->task->public_id, $world->deployment->public_id, (string) $world->prReview->pr_number, (string) $world->thread->id, (string) $world->task->id, (string) $world->deployment->id, (string) $world->attachment->id, urlencode(VisibilityWorld::HOSTNAME), 'missing-preview.test', VisibilityWorld::HOSTNAME],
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

/**
 * The probes above name records that do not exist, so some answer the owner with 404 too and prove nothing. Here the
 * record exists: the owner gets past the lookup of it, so a stranger is refused by the check on the thread.
 */
it('refuses a stranger behind the lookup when the record in the URL exists', function (): void {
    $world = VisibilityWorld::build();
    $world->thread->forceFill(['is_idea' => true, 'has_public_repo_limits' => true, 'source' => 'sentry'])->saveQuietly();
    Storage::fake('artifacts');
    Storage::disk('artifacts')->put(StepImages::path($world->thread, str_repeat('0', 64) . '.png'), 'png');
    LinearOauthConnection::factory()->create();
    $probes = VisibilityRoutes::probes($world);
    $on = ['thread_id' => $world->thread->id];
    $item = ReviewAddressItem::factory()->create([...$on, 'source' => 'teammate', 'kind' => 'thread', 'reply_body' => 'Done', 'reply_status' => 'draft']);
    ArmedMerge::factory()->create([...$on, 'thread_repository_id' => $world->pullRequestRow->id]);
    $outside = ArmedMerge::factory()->create([...$on, 'thread_repository_id' => ThreadRepository::factory()->withPullRequest(8)]);
    $payloads = ['repo' => VisibilityWorld::REPO, 'number' => $world->pullRequestRow->pull_request_number, 'key' => $item->item_key];
    $records = [
        'armed-merges/1' => "armed-merges/{$outside->id}",
        'decisions/5' => 'decisions/' . ThreadDecision::factory()->create($on)->id,
        'notes/5' => 'notes/' . ThreadNote::factory()->create($on)->id,
        'connection-requests/5' => 'connection-requests/' . ThreadConnectionRequest::factory()->create([...$on, 'kind' => 'sensitive'])->id,
        'access-requests/5' => 'access-requests/' . ThreadAccessRequest::factory()->create($on)->id,
        'linear-issues/5' => 'linear-issues/' . ThreadLinearIssue::factory()->create([...$on, 'check_state' => 'asking'])->id,
        'review-questions/999999' => 'review-questions/' . ReviewQuestionCard::factory()->create($on)->id,
        'review-items/999999' => "review-items/{$item->id}",
        'reviews/12' => "reviews/{$world->pullRequestRow->pull_request_number}",
        'example/web' => VisibilityWorld::REPO,
    ];
    $names = [
        'threads.access-requests.approve', 'threads.access-requests.decline', 'threads.armed-merges.destroy',
        'threads.connection-requests.decide', 'threads.connections.destroy', 'threads.connections.store',
        'threads.linear-issues.preview', 'threads.review-items', 'threads.review-loop', 'threads.reviews.once', 'threads.step-images.show',
        'threads.decisions.choose', 'threads.decisions.pick', 'threads.decisions.prefer', 'threads.decisions.withdraw',
        'threads.idea.update', 'threads.linear-issues.answer', 'threads.linear-issues.destroy', 'threads.notes.destroy',
        'threads.notes.update', 'threads.pull-requests.armed-merge.destroy', 'threads.review-items.reply.post',
        'threads.review-items.reply.update', 'threads.review-items.take-off', 'threads.review-questions.draft',
        'threads.review-questions.send', 'threads.reviews.findings', 'threads.reviews.range',
    ];
    accessSweepFindsHiddenThreads();
    $wrong = [];

    foreach ($names as $name) {
        $uri = strtr($probes[$name]['uri'], $records);
        $probes[$name]['payload'] = [...$probes[$name]['payload'], ...array_intersect_key($payloads, $probes[$name]['payload'])];
        $owner = accessSweepSend($this, $world->owner, $probes[$name], $uri)[0]->getStatusCode();
        $stranger = accessSweepSend($this, $world->other, $probes[$name], $uri)[0]->getStatusCode();

        if ($owner === 404 || ! in_array($stranger, [403, 404], true)) {
            $wrong[$name] = "owner {$owner}, stranger {$stranger}";
        }
    }

    expect($wrong)->toBe([]);
});
