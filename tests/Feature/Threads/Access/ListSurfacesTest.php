<?php

use App\Enums\ThreadBlockReason;
use App\Enums\ThreadListFilter;
use App\Models\AiUsage;
use App\Models\Artifact;
use App\Models\BranchDeployment;
use App\Models\CoOwnerRequest;
use App\Models\PrReview;
use App\Models\TaskAttachment;
use App\Models\TaskRun;
use App\Models\TelemetryEvent;
use App\Models\Thread;
use App\Models\User;
use App\Models\VideoMetric;
use App\Models\YakTask;
use App\Services\Telemetry\AnalyticsReport;
use App\Services\Threads\ThreadList;
use App\Services\Threads\ThreadNotificationGuard;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Once;
use Inertia\Testing\AssertableInertia;
use Tests\Support\VisibilityRoutes;
use Tests\Support\VisibilityWorld;

beforeEach(function (): void {
    $this->withoutVite();
    $this->world = VisibilityWorld::build();
    $this->teamThread = Thread::factory()->create(['title' => 'Visible team thread', 'blocked_reason' => ThreadBlockReason::UsageLimit]);
    $this->world->thread->update(['blocked_reason' => ThreadBlockReason::UsageLimit]);
    $this->world->child->update(['blocked_reason' => ThreadBlockReason::UsageLimit]);
});

/** Removes the private graph, leaving only the team thread. */
function accessRemovePrivateGraph(VisibilityWorld $world): void
{
    Schema::disableForeignKeyConstraints();
    foreach ([AiUsage::class, TelemetryEvent::class, CoOwnerRequest::class, PrReview::class, Artifact::class, TaskAttachment::class, BranchDeployment::class, TaskRun::class, YakTask::class] as $model) {
        $model::withoutGlobalScopes()->whereIn($model === CoOwnerRequest::class ? 'task_id' : ($model === YakTask::class ? 'id' : 'yak_task_id'), [$world->task->id, $world->childTask->id])->delete();
    }
    Thread::withoutGlobalScopes()->whereIn('id', [$world->thread->id, $world->child->id])->delete();
    Schema::enableForeignKeyConstraints();
}

/** What a list page gives this person, asked with nothing remembered from the request before. */
function accessListProps($test, string $uri, User $user): array
{
    Auth::forgetGuards();
    app()->forgetScopedInstances();
    Once::flush();
    Cache::flush();
    $response = $test->actingAs($user->fresh())->get($uri);

    if (str_contains((string) $response->headers->get('Content-Type'), 'json')) {
        return $response->json();
    }

    return $response->getStatusCode() === 200 ? AssertableInertia::fromTestResponse($response)->toArray()['props'] : ['status' => $response->getStatusCode()];
}

it('shows a private thread and its child in the thread list to the owner only', function (): void {
    foreach (['other', 'admin'] as $stranger) {
        foreach (['mine', 'everyone'] as $filter) {
            $list = ThreadList::for($this->world->{$stranger}, ThreadListFilter::from($filter));
            $encoded = json_encode($list);

            expect($encoded)->not->toContain(VisibilityWorld::TITLE)
                ->and($encoded)->not->toContain(VisibilityWorld::REPO)
                ->and($list['needsYouCount'])->toBe(0);
        }
    }

    $list = ThreadList::for($this->world->owner, ThreadListFilter::Everyone);

    expect(collect([...$list['needsYou'], ...$list['threads']])->pluck('id')->all())->toContain($this->world->thread->public_id)
        ->and(collect($list['needsYou'])->firstWhere('id', $this->world->thread->public_id)['children'])->toHaveCount(1)
        ->and($list['needsYouCount'])->toBe(1);
});

it('renders list surfaces for a stranger as if the private graph did not exist', function (array $names): void {
    $uris = [];
    foreach ($names as $name) {
        $uris[$name] = '/' . ltrim(str_replace(['{path?}', '{path}'], '', VisibilityRoutes::applicationRoutes()[$name]->uri()), '/');
    }
    $pages = function () use ($uris): array {
        $seen = [];
        foreach ($uris as $name => $uri) {
            foreach (['other', 'admin'] as $stranger) {
                $seen["{$name} as {$stranger}"] = accessListProps($this, $uri, $this->world->{$stranger});
            }
        }

        return $seen;
    };

    $before = $pages();
    foreach ($before as $page => $props) {
        expect(json_encode($props))->not->toContain(VisibilityWorld::TITLE)
            ->and(json_encode($props))->not->toContain(VisibilityWorld::BRANCH);
    }

    accessRemovePrivateGraph($this->world);

    expect($pages())->toEqual($before);
})->with(function () {
    foreach (array_chunk(VisibilityRoutes::lists(), 4) as $names) {
        yield implode(', ', $names) => [$names];
    }
});

it('keeps the private graph out of palette search for a stranger and finds it for the owner', function (): void {
    $search = fn (User $user, string $query): string => json_encode($this->actingAs($user)->getJson(route('palette.search', ['query' => $query]))->assertOk()->json());

    foreach (['other', 'admin'] as $stranger) {
        foreach ([VisibilityWorld::TITLE, VisibilityWorld::REPO, VisibilityWorld::BRANCH, 'Quarterly', 'payroll', 'layoff'] as $query) {
            $encoded = $search($this->world->{$stranger}, $query);

            expect($encoded)->not->toContain(VisibilityWorld::TITLE)
                ->and($encoded)->not->toContain(VisibilityWorld::REPO)
                ->and($encoded)->not->toContain(VisibilityWorld::BRANCH);
        }
    }

    expect($search($this->world->owner, 'Quarterly'))->toContain($this->world->thread->public_id);
});

it('keeps a private thread and its child out of notification recipients', function (): void {
    $recipients = fn (Thread $thread) => array_map(
        fn (User $user) => $user->id,
        app(ThreadNotificationGuard::class)->recipientsFor($thread, [$this->world->owner, $this->world->other, $this->world->admin]),
    );

    expect($recipients($this->world->thread))->toBe([$this->world->owner->id])
        ->and($recipients($this->world->child))->toBe([$this->world->owner->id])
        ->and($recipients($this->teamThread))->toHaveCount(3);
});

it('hides private-thread telemetry from the analytics page and keeps it for the owner', function (): void {
    $untied = TelemetryEvent::factory()->named('untied.event')->create(['repo' => 'open/repo']);
    $teamTask = YakTask::factory()->create(['thread_id' => $this->teamThread->id, 'repo' => 'open/repo']);
    TelemetryEvent::factory()->named('team.event')->create(['yak_task_id' => $teamTask->id, 'repo' => 'open/repo']);
    $privateMarkers = [VisibilityWorld::REPO, 'threads/' . $this->world->thread->public_id, 'pr.opened', '"pr_number":77'];

    foreach (['owner' => true, 'other' => false, 'admin' => false] as $viewer => $sees) {
        $encoded = json_encode(accessListProps($this, '/analytics', $this->world->{$viewer}), JSON_UNESCAPED_SLASHES);

        foreach ($privateMarkers as $marker) {
            $sees ? expect($encoded)->toContain($marker) : expect($encoded)->not->toContain($marker);
        }

        expect($encoded)->toContain($untied->name)->toContain('team.event');
    }
});

it('scopes the report explorer to the signed-in user', function (): void {
    $explorer = fn () => (new AnalyticsReport('30d'))->explorer();

    $this->actingAs($this->world->other);
    expect($explorer()['names'])->not->toContain('pr.opened')->and($explorer()['rows'])->toBeEmpty();

    $this->actingAs($this->world->owner);
    expect($explorer()['names'])->toContain('pr.opened')->and($explorer()['rows'])->toHaveCount(1);
});

it('hides private-thread AI spend and video renders from the costs page', function (): void {
    AiUsage::factory()->create(['yak_task_id' => null, 'cost_usd' => 0.25]);
    VideoMetric::factory()->create(['yak_task_id' => $this->world->task->id]);
    $filtered = '?repo=' . VisibilityWorld::REPO;
    $seen = [];

    foreach (['owner', 'other', 'admin'] as $viewer) {
        foreach (['filtered' => $filtered, 'unfiltered' => ''] as $label => $query) {
            $props = accessListProps($this, '/costs' . $query, $this->world->{$viewer});
            $spend = $props['summary']['apiSpend'];
            $seen["{$viewer} {$label}"] = [(float) $spend['amount'], $spend['calls']];
        }
        $seen["{$viewer} renders"] = $props['videoSummary']['rendered'];
    }

    expect($seen)->toBe([
        'owner filtered' => [1.5, 1], 'owner unfiltered' => [1.75, 2], 'owner renders' => 1,
        'other filtered' => [0.0, 0], 'other unfiltered' => [0.25, 1], 'other renders' => 0,
        'admin filtered' => [0.0, 0], 'admin unfiltered' => [0.25, 1], 'admin renders' => 0,
    ]);
});
