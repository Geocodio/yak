<?php

use App\Channels\GitHub\AppService;
use App\Enums\RepositoryPermission;
use App\Models\Artifact;
use App\Models\Observation;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadShare;
use App\Models\User;
use App\Services\PreviewAccess;
use App\Services\Threads\ThreadEventWindow;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Support\VisibilityRoutes;
use Tests\Support\VisibilityWorld;

/*
 * Every route of Yak, opened by people who cannot open the repository on GitHub. The thread is visible to the whole team,
 * so only the repository keeps them out. A new route is part of the sweep as soon as it exists.
 */
beforeEach(function (): void {
    $this->withoutVite();
    Queue::fake();
    Bus::fake();
    Http::fake();
    Process::fake();
    $github = Mockery::mock(AppService::class);
    $github->shouldReceive('getPullRequest')->andReturn([]);
    $github->shouldReceive('knownAppBotLogin')->andReturn('yak-test[bot]');
    app()->instance(AppService::class, $github);
    config(['yak.deployments.hostname_suffix' => 'test', 'yak.channels.github.installation_id' => 42]);
    $this->mock(ThreadEventWindow::class, fn ($window) => $window->shouldReceive('since')->andReturn(null));

    $this->world = VisibilityWorld::forTeamControl();
    askGitHubWhoOpensRepositories();
    $this->secret = Repository::query()->where('slug', VisibilityWorld::REPO)->firstOrFail();
    $this->secret->update(['name' => 'Payroll secrets', 'description' => 'Salaries of everyone']);
    $this->world->deployment->update(['repository_id' => $this->secret->id]);
    Observation::factory()->create(['repo' => VisibilityWorld::REPO, 'yak_task_id' => null]);
    letOpen($this->secret, RepositoryPermission::Admin, $this->world->owner);
    letOpen(Repository::factory()->create(['slug' => 'secret-acme/extra']), RepositoryPermission::Write, $this->world->owner);
    letOpen(Repository::factory()->create(['slug' => 'acme/open']), RepositoryPermission::Admin, $this->world->other, $this->world->admin);
    $this->unlinked = User::factory()->create();
});

/** A person who cannot open the repository: a teammate, an administrator of Yak, somebody without GitHub, or one the thread is shared with. */
function stranger(object $test, string $name): User
{
    return $name === 'unlinked' ? $test->unlinked : $test->world->{$name};
}

/** What a page must never hold for somebody who cannot open the repository. */
function assertHoldsNoSecret(string $content, string $where, bool $isAskedByName = false): void
{
    $content = str_replace('\/', '/', $content);

    foreach ([VisibilityWorld::TITLE, VisibilityWorld::BRANCH, 'Payroll secrets', 'Salaries of everyone', 'secret-acme/extra', ...($isAskedByName ? [] : [VisibilityWorld::REPO])] as $secret) {
        expect(str_contains($content, $secret))->toBeFalse("{$where} gives away “{$secret}”.");
    }
}

/** @return array<string, Route> the GET routes that take no required parameter */
function plainPages(): array
{
    return array_filter(VisibilityRoutes::applicationRoutes(), fn (Route $route, string $name): bool => in_array('GET', $route->methods(), true)
        && preg_match('/\{[^}?]+\}/', $route->uri()) !== 1
        && ! str_starts_with($route->uri(), 'internal/')
        && ! str_starts_with($route->uri(), 'auth/')
        // Signs in, or serves a file of the build.
        && ! in_array($name, ['auth.google', 'auth.google.callback', 'settings.github.connect', 'settings.github.callback', 'install', 'shared-files.mermaid'], true), ARRAY_FILTER_USE_BOTH);
}

it('answers every surface of the thread like a missing one', function (string $name, string $stranger) {
    $world = $this->world;
    $probe = VisibilityRoutes::probes($world)[$name];
    $send = fn (string $uri) => $this->actingAs(stranger($this, $stranger))->call($probe['method'], $uri, $probe['payload'] ?? []);

    $missing = $send($probe['missingUri']);
    $hidden = $send($probe['uri']);

    expect($hidden->getStatusCode())->toBe($missing->getStatusCode(), $name);
    assertHoldsNoSecret((string) $hidden->getContent(), "{$name} as {$stranger}", str_contains($probe['uri'], VisibilityWorld::REPO));
})->with(function () {
    foreach (VisibilityRoutes::probeNames() as $name) {
        foreach (['other', 'admin', 'unlinked', 'sharedViewer'] as $stranger) {
            yield "{$name} as {$stranger}" => [$name, $stranger];
        }
    }
});

it('answers every route of the repository like one that does not exist', function (string $stranger) {
    $routes = array_filter(VisibilityRoutes::applicationRoutes(), fn (Route $route): bool => str_contains($route->uri(), 'repos/{repository}'));
    expect(count($routes))->toBeGreaterThan(20);

    foreach ($routes as $name => $route) {
        $uri = fn (string $slug): string => '/' . strtr($route->uri(), ['{repository}' => $slug, '{task}' => $this->world->task->public_id, '{section}' => 'review', '{number}' => '77']);
        $method = $route->methods()[0];

        $missing = $this->actingAs(stranger($this, $stranger))->call($method, $uri('nobody/nothing'));
        $hidden = $this->actingAs(stranger($this, $stranger))->call($method, $uri(VisibilityWorld::REPO));

        expect($hidden->getStatusCode())->toBe($missing->getStatusCode(), "{$name} tells {$stranger} that the repository exists.")
            // 405 comes from a write route whose address another route reads.
            ->and($hidden->getStatusCode())->toBeIn([404, 405], $name);
    }
})->with(['other', 'admin', 'unlinked']);

it('names the repository on no page', function (string $stranger) {
    foreach (plainPages() as $name => $route) {
        $response = $this->actingAs(stranger($this, $stranger))->get('/' . $route->uri());

        expect($response->getStatusCode())->toBeLessThan(500, $name);
        assertHoldsNoSecret((string) $response->baseResponse->getContent(), "{$name} as {$stranger}");
    }
})->with(['other', 'admin', 'unlinked']);

it('shows the repository to somebody who can open it', function () {
    $this->actingAs($this->world->owner);

    expect(str_replace('\/', '/', (string) $this->get('/repos')->getContent()))->toContain(VisibilityWorld::REPO)
        ->and((string) $this->get(route('threads.log'))->getContent())->toContain(VisibilityWorld::TITLE);
    $this->get("/threads/{$this->world->thread->public_id}")->assertOk();
});

it('finds nothing of the repository in the palette', function (string $stranger) {
    foreach ([VisibilityWorld::TITLE, VisibilityWorld::REPO, VisibilityWorld::BRANCH, 'payroll', 'layoff', '#77', '77'] as $query) {
        $answer = $this->actingAs(stranger($this, $stranger))->getJson(route('palette.search', ['query' => $query]))->assertOk();
        assertHoldsNoSecret((string) json_encode(collect($answer->json())->except('query')->all(), JSON_UNESCAPED_SLASHES), "palette search for {$query}");
    }
})->with(['other', 'admin', 'unlinked']);

it('starts no thread there', function (string $stranger) {
    $before = Thread::withoutGlobalScopes()->count();

    $this->actingAs(stranger($this, $stranger))->post(route('threads.store'), ['repo' => VisibilityWorld::REPO, 'mode' => 'research', 'description' => 'List the salaries'])->assertSessionHasErrors(['repo' => 'The selected repo is invalid.']);

    expect(Thread::withoutGlobalScopes()->count())->toBe($before);
})->with(['other', 'admin', 'unlinked']);

it('refuses the live channel of the repository', function () {
    config(['broadcasting.default' => 'reverb', 'broadcasting.connections.reverb.key' => 'key', 'broadcasting.connections.reverb.secret' => 'secret', 'broadcasting.connections.reverb.app_id' => 'app']);
    Broadcast::purge();
    require base_path('routes/channels.php');
    $join = fn (User $user, string $channel) => $this->actingAs($user)->post('/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => $channel]);

    foreach (["private-repository.{$this->secret->id}", "private-thread.{$this->world->thread->public_id}"] as $channel) {
        $join($this->world->owner, $channel)->assertOk();

        foreach (['other', 'admin', 'unlinked'] as $stranger) {
            $join(stranger($this, $stranger), $channel)->assertForbidden();
        }
    }
});

it('answers the phone about a shared thread like a missing one', function (string $name) {
    ['thread' => $thread, 'owner' => $owner, 'placeholders' => $placeholders] = sweepThread();
    foreach (['example/api', 'example/web'] as $slug) {
        letOpen(Repository::query()->where('slug', $slug)->firstOrFail(), RepositoryPermission::Write, $owner);
    }
    $recipient = User::factory()->withGitHub(777, 'recipient')->create();
    ThreadShare::factory()->create(['thread_id' => $thread->id, 'user_id' => $recipient->id]);
    $probe = VisibilityRoutes::appThreadProbes()[$name];

    $missing = appRouteSweepRequest($this, $probe, 'zzzzzzzz', phoneHeadersFor($recipient), $placeholders)->assertNotFound();
    appRouteSweepRequest($this, $probe, $thread->public_id, phoneHeadersFor($recipient), $placeholders)->assertNotFound()->assertExactJson($missing->json());
})->with(array_keys(VisibilityRoutes::appThreadProbes()));

it('names the repository in no list of the phone', function (string $stranger) {
    foreach (['/threads', '/threads?filter=everyone', '/threads/new', '/search?query=payroll', '/search?query=layoff', '/me'] as $path) {
        $response = $this->getJson("/api/app/v1{$path}", phoneHeadersFor(stranger($this, $stranger)));

        expect($response->getStatusCode())->toBeLessThan(500, $path);
        assertHoldsNoSecret((string) $response->getContent(), "{$path} on the phone");
    }
})->with(['other', 'admin', 'unlinked']);

it('keeps a file that is shared with the team among people who can open the repository', function () {
    $file = $this->world->sharedFile;
    $file->forceFill(['shared_with_team' => true])->save();
    Storage::disk('artifacts')->put((string) $file->disk_path, 'Salaries');

    $this->actingAs($this->world->owner)->get("/files/{$file->public_id}")->assertOk();

    foreach (['other', 'admin', 'unlinked', 'sharedViewer'] as $stranger) {
        $this->actingAs(stranger($this, $stranger))->get("/files/{$file->public_id}")->assertNotFound();
    }
});

it('keeps the preview of a branch without a thread among people who can open the repository', function () {
    $deployment = $this->world->deployment;
    $deployment->forceFill(['yak_task_id' => null])->save();
    $access = app(PreviewAccess::class);

    expect($access->mayEnter(VisibilityWorld::HOSTNAME, $this->world->owner->id))->toBeTrue()
        ->and($access->mayEnter(VisibilityWorld::HOSTNAME, $this->world->other->id))->toBeFalse()
        ->and($access->mayEnter(VisibilityWorld::HOSTNAME, $this->world->admin->id))->toBeFalse();
    $this->actingAs($this->world->other)->get("/deployments/{$deployment->public_id}")->assertNotFound();
});

it('keeps the walkthrough of a pull request among people who can open the repository', function () {
    $task = $this->world->task;
    Artifact::factory()->for($task, 'task')->create(['type' => 'video_cut', 'role' => 'cut', 'filename' => 'cut.mp4', 'disk_path' => "{$task->id}/cut.mp4"]);
    Storage::disk('artifacts')->put("{$task->id}/cut.mp4", '0123456789');

    foreach (['walkthroughs.show', 'walkthroughs.video'] as $route) {
        $this->actingAs($this->world->owner)->get(route($route, $task))->assertOk();

        foreach (['other', 'admin', 'unlinked', 'sharedViewer'] as $stranger) {
            $this->actingAs(stranger($this, $stranger))->get(route($route, $task))->assertNotFound();
        }
    }
});
