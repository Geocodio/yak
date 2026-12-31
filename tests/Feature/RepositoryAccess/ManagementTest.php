<?php

use App\DataTransferObjects\RepositoryAccessResult;
use App\Enums\RepositoryPermission;
use App\Http\Controllers\Repositories\GitHubRepoSearchController;
use App\Jobs\Repositories\SyncRepositoryPeopleJob;
use App\Mail\DatasetProblemMail;
use App\Models\Dataset;
use App\Models\Repository;
use App\Models\RepositoryPerson;
use App\Models\ReviewTuningSuggestion;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Datasets\DatasetNotifier;
use App\Services\Threads\Repos\RepositoryCardPublisher;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    $this->admin = User::factory()->create(['is_admin' => true]);
    $this->member = User::factory()->create(['is_admin' => false]);
});

it('lets anyone add the repositories they administer on GitHub, and only those', function () {
    Queue::fake();
    offerRepositories($this->member, 'acme/mine', ['full_name' => 'acme/readable', 'permission' => 'read'], ['full_name' => 'acme/writable', 'permission' => 'write']);
    $item = fn (string $fullName): array => ['selected_github_repo' => $fullName, 'name' => 'x', 'default_branch' => 'main', 'ci_system' => 'none'];

    $this->actingAs($this->member)->get('/repos/create')
        ->assertInertia(fn ($page) => $page->has('catalog.repositories', 1)->where('catalog.repositories.0.fullName', 'acme/mine')->where('catalog.connect', null));
    $this->actingAs($this->member)->post('/repos/bulk', ['repositories' => [$item('acme/mine'), $item('acme/readable'), $item('acme/writable'), $item('acme/never-heard-of')]])
        ->assertSessionHasErrors(['repositories.1.selected_github_repo', 'repositories.2.selected_github_repo', 'repositories.3.selected_github_repo'])
        ->assertSessionHas('added', ['acme/mine']);

    expect(Repository::selectable()->pluck('slug')->all())->toBe(['acme/mine']);
});

it('lets an admin of Yak add whatever they can open', function () {
    offerRepositories($this->admin, ['full_name' => 'acme/readable', 'permission' => 'read']);

    $this->actingAs($this->admin)->get('/repos/create')->assertInertia(fn ($page) => $page->has('catalog.repositories', 1));
});

it('adds nothing from an answer that GitHub gave long ago', function () {
    Queue::fake();
    offerRepositories($this->member, 'acme/mine');
    $this->travel(20)->minutes();

    $this->actingAs($this->member)->post('/repos/bulk', ['repositories' => [['selected_github_repo' => 'acme/mine', 'name' => 'x', 'default_branch' => 'main', 'ci_system' => 'none']]])
        ->assertSessionHasErrors(['repositories.0.selected_github_repo']);

    expect(Repository::selectable()->count())->toBe(0);
});

it('asks somebody to connect GitHub before it lists anything', function () {
    config(['yak.channels.github.installation_id' => 42]);

    $this->actingAs($this->member)->get('/repos/create')->assertInertia(fn ($page) => $page->where('catalog.connect', 'connect')->has('catalog.repositories', 0));

    $this->member->forceFill(['github_id' => 7, 'github_login' => 'member'])->save();

    $this->actingAs($this->member)->get('/repos/create')->assertInertia(fn ($page) => $page->where('catalog.connect', 'reconnect'));
});

it('shows a repository to whoever added it before GitHub was read', function () {
    Queue::fake();
    askGitHubWhoOpensRepositories();
    offerRepositories($this->member, 'acme/mine');

    $this->actingAs($this->member)->post('/repos/bulk', ['repositories' => [['selected_github_repo' => 'acme/mine', 'name' => 'mine', 'default_branch' => 'main', 'ci_system' => 'none']]])->assertSessionHasNoErrors();

    $this->actingAs($this->member)->get('/repos/acme/mine/edit')->assertOk()->assertInertia(fn ($page) => $page->where('header.canEdit', true));
    $this->actingAs($this->admin)->get('/repos/acme/mine/edit')->assertNotFound();
    Queue::assertPushed(SyncRepositoryPeopleJob::class);
});

it('shows the setup progress of a repository only to people who can open it', function () {
    askGitHubWhoOpensRepositories();
    letOpen(Repository::factory()->create(['slug' => 'acme/mine']), RepositoryPermission::Admin, $this->member);
    $rows = fn (User $viewer): array => $this->actingAs($viewer)->get(route('repos.adding', ['ids' => ['acme/mine']]))->assertOk()->inertiaProps('repositories');

    expect($rows($this->member))->toHaveCount(1)->and($rows($this->admin))->toBe([]);
});

it('keeps what reaches past one repository for admins of Yak, wherever in the request it is sent', function () {
    Http::fake();
    Queue::fake();
    askGitHubWhoOpensRepositories();
    $default = Repository::factory()->default()->create();
    $repository = Repository::factory()->create(['slug' => 'acme/mine', 'github_full_name' => 'acme/mine', 'git_url' => 'https://github.com/acme/mine.git']);
    letOpen($repository, RepositoryPermission::Admin, $this->member);
    $fields = ['is_default' => true, 'sentry_projects' => ['payroll'], 'slug' => 'acme/other', 'path' => '/etc'];

    $this->actingAs($this->member)->patch('/repos/acme/mine', ['name' => 'Renamed', ...$fields])->assertSessionHasNoErrors();
    $this->actingAs($this->member)->patch('/repos/acme/mine?' . http_build_query($fields), ['name' => 'Renamed'])->assertSessionHasNoErrors();
    $this->actingAs($this->member)->patch('/repos/acme/mine', ['git_url' => 'https://github.com/acme/payroll.git'])->assertSessionHasErrors(['git_url']);

    $repository->refresh();
    expect($repository->name)->toBe('Renamed')
        ->and($repository->is_default)->toBeFalse()
        ->and($repository->sentry_projects)->toBeNull()
        ->and($repository->slug)->toBe('acme/mine')
        ->and($repository->path)->not->toBe('/etc')
        ->and($repository->git_url)->toBe('https://github.com/acme/mine.git')
        ->and($default->refresh()->is_default)->toBeTrue();
});

it('names the GitHub repository from the link and carries the thread along', function () {
    Http::fake();

    $this->actingAs($this->admin)->get('/repos/create?repo=acme/docs&thread=abc123')
        ->assertInertia(fn ($page) => $page->where('prefill.repo', 'acme/docs')->where('prefill.thread', 'abc123'));
    $this->actingAs($this->admin)->get('/repos/create?repo=../nope')
        ->assertInertia(fn ($page) => $page->where('prefill.repo', null)->where('prefill.thread', null));
});

it('returns to the thread after a bulk add, however many repositories were added', function () {
    Queue::fake();
    $thread = Thread::factory()->create(['visibility' => 'team']);
    offerRepositories($this->admin, 'acme/one', 'acme/two');
    $item = fn (string $name, int $id): array => ['selected_github_repo' => "acme/{$name}", 'selected_github_repo_id' => $id, 'name' => $name, 'default_branch' => 'main', 'ci_system' => 'none'];

    $this->actingAs($this->admin)->post('/repos/bulk', ['thread' => $thread->public_id, 'repositories' => [$item('one', 1), $item('two', 2)]])
        ->assertRedirect(route('threads.show', $thread));
    expect(Repository::query()->whereIn('slug', ['acme/one', 'acme/two'])->count())->toBe(2);
});

it('returns to the thread the link came from after saving, and to the settings without one', function () {
    $thread = Thread::factory()->create(['visibility' => 'team']);
    offerRepositories($this->admin, 'acme/docs', 'acme/lib');
    $payload = ['name' => 'docs', 'selected_github_repo' => 'acme/docs', 'git_url' => 'https://github.com/acme/docs.git', 'default_branch' => 'main', 'ci_system' => 'none'];

    $this->actingAs($this->admin)->post('/repos', [...$payload, 'thread' => $thread->public_id])->assertRedirect(route('threads.show', $thread));
    $this->actingAs($this->admin)->post('/repos', [...$payload, 'name' => 'lib', 'selected_github_repo' => 'acme/lib', 'git_url' => 'https://github.com/acme/lib.git'])->assertRedirect();

    expect(Repository::query()->whereIn('slug', ['acme/docs', 'acme/lib'])->count())->toBe(2);
});

it('keeps every change to an existing repository from members', function () {
    $repository = Repository::factory()->create(['slug' => 'acme-docs']);
    $task = YakTask::factory()->create(['repo' => $repository->slug]);
    $routes = [
        'PATCH ', 'DELETE ', 'POST /toggle-active', 'POST /rerun-setup', 'POST /config/refresh', 'POST /config/migrate', 'POST /review-open-prs',
        'POST /concerns/draft', 'POST /rebuild-deployments', 'PUT /manifest', 'PUT /approvals', 'POST /approvals/check', 'POST /approvals/review/1',
        'PUT /automation-budget', 'POST /dataset/enable', 'POST /dataset/disable', 'POST /dataset/retry', 'POST /sentry-alerts/retry', "POST /runs/{$task->public_id}/retry",
    ];

    foreach ($routes as $route) {
        [$method, $path] = explode(' ', $route);

        expect($this->actingAs($this->member)->call($method, "/repos/{$repository->slug}{$path}")->status())->toBe(403, $route);
    }
});

it('lets an admin past the gate of an existing repository and tells a member the settings are read-only', function () {
    $repository = Repository::factory()->create(['slug' => 'acme-docs']);

    expect($this->actingAs($this->admin)->patch("/repos/{$repository->slug}", [])->status())->not->toBe(403);
    $this->actingAs($this->admin)->get("/repos/{$repository->slug}/edit")->assertInertia(fn ($page) => $page->where('header.canEdit', true));
    $this->actingAs($this->member)->get("/repos/{$repository->slug}/edit")->assertOk()->assertInertia(fn ($page) => $page->where('header.canEdit', false));
});

it('finds the exact repository however many others share its name', function () {
    $privateKey = testRsaKey();
    config()->set('yak.channels.github.app_id', '999');
    config()->set('yak.channels.github.private_key', $privateKey);
    config()->set('yak.channels.github.installation_id', 42);
    $others = array_map(fn (int $number): string => "other/docs-{$number}", range(1, 60));
    Http::fake([
        'api.github.com/repos/acme/docs' => Http::response(['id' => 7, 'full_name' => 'acme/docs', 'name' => 'docs', 'default_branch' => 'main', 'clone_url' => 'https://github.com/acme/docs.git', 'private' => true]),
        ...installationFakes(['contents' => 'read'], $others, withTokens: true),
    ]);

    expect(app(GitHubRepoSearchController::class)->addable('acme/docs')['fullName'] ?? null)->toBe('acme/docs');
});

it('lets the GitHub admin of a repository change its deep review, and not the values of every repository', function () {
    askGitHubWhoOpensRepositories();
    $repository = Repository::factory()->create(['slug' => 'acme/mine']);
    letOpen($repository, RepositoryPermission::Admin, $this->member);

    $this->actingAs($this->member)->put(route('repos.review-deep.update', $repository), ['large_change_lines' => 900])->assertSessionHasNoErrors()->assertRedirect();
    $this->actingAs($this->member)->put(route('settings.pr-review.update'), ['large_change_lines' => 900])->assertForbidden();

    expect($repository->refresh()->pr_review_deep_overrides)->toMatchArray(['large_change_lines' => 900]);
});

describe('what an admin of Yak reads and gets about a repository', function () {
    beforeEach(function () {
        Queue::fake();
        Http::fake();
        askGitHubWhoOpensRepositories();
        $this->outside = User::factory()->withGitHub(501, 'outside')->create(['is_admin' => true]);
        $this->repository = Repository::factory()->create(['slug' => 'acme/mine', 'github_full_name' => 'acme/mine']);
        letOpen($this->repository, RepositoryPermission::Admin, $this->admin, $this->member);
    });

    it('sends the names of all Sentry projects to an admin of Yak only', function () {
        config(['yak.channels.sentry.auth_token' => 'token', 'yak.channels.sentry.org_slug' => 'acme']);
        $state = fn (User $viewer): array => $this->actingAs($viewer)->get('/repos/acme/mine/edit')->assertOk()->inertiaProps('sentryProjects');

        expect($state($this->member))->toBe(['state' => 'ready', 'data' => [], 'updatedAt' => null, 'error' => null])
            ->and($state($this->admin)['state'])->toBe('loading');
    });

    it('refuses Sentry projects in a bulk add from somebody who is not an admin of Yak', function () {
        offerRepositories($this->member, 'acme/one', 'acme/two');
        $item = fn (string $name): array => ['selected_github_repo' => "acme/{$name}", 'name' => $name, 'default_branch' => 'main', 'ci_system' => 'none'];

        $this->actingAs($this->member)->post('/repos/bulk', ['repositories' => [[...$item('one'), 'sentry_projects' => ['payroll']], $item('two')]])
            ->assertSessionHasErrors(['repositories.0.sentry_projects'])
            ->assertSessionHas('added', ['acme/two']);

        expect(Repository::query()->withoutVisibilityScope()->where('slug', 'acme/one')->exists())->toBeFalse();
    });

    it('does not delete a repository because its tasks are hidden from the admin', function () {
        YakTask::factory()->create(['repo' => 'acme/mine', 'thread_id' => Thread::factory()->private($this->outside)->create(['repo' => 'acme/mine'])->id]);

        $this->actingAs($this->admin)->delete('/repos/acme/mine')->assertSessionHas('error', 'Cannot delete a repository with tasks.');

        expect($this->repository->fresh())->not->toBeNull();
    });

    it('counts only the tuning suggestions that the admin can open', function () {
        ReviewTuningSuggestion::factory()->create();
        ReviewTuningSuggestion::factory()->create(['scope' => 'acme/mine']);
        $count = fn (User $viewer): int => $this->actingAs($viewer)->get(route('pr-reviews'))->inertiaProps('operationsPanel.tuningSuggestions');

        expect($count($this->admin))->toBe(2)->and($count($this->outside))->toBe(1);
    });

    it('tells only the admins who can open the repository about its data', function () {
        Mail::fake();
        $dataset = Dataset::factory()->command()->enabled()->create(['repository_id' => $this->repository->id]);

        app(DatasetNotifier::class)->problem($dataset, 'It stopped.');

        Mail::assertSent(DatasetProblemMail::class, fn (DatasetProblemMail $mail): bool => $mail->hasTo($this->admin->email));
        Mail::assertNotSent(DatasetProblemMail::class, fn (DatasetProblemMail $mail): bool => $mail->hasTo($this->outside->email));
    });

    it('tells who administers the repository on GitHub when no admin of Yak can open it, and tries again when nobody can', function () {
        Mail::fake();
        RepositoryPerson::query()->where('github_id', $this->admin->github_id)->delete();
        $dataset = Dataset::factory()->command()->enabled()->create(['repository_id' => $this->repository->id]);
        letOpen($this->repository, RepositoryPermission::Read, $this->member);

        app(DatasetNotifier::class)->problem($dataset, 'It stopped.');
        Mail::assertNothingSent();
        expect($dataset->fresh()->admins_notified_at)->toBeNull();

        letOpen($this->repository, RepositoryPermission::Admin, $this->member);
        app()->forgetScopedInstances();
        app(DatasetNotifier::class)->problem($dataset->fresh(), 'It stopped.');

        Mail::assertSent(DatasetProblemMail::class, 1);
        Mail::assertSent(DatasetProblemMail::class, fn (DatasetProblemMail $mail): bool => $mail->hasTo($this->member->email));
        expect($dataset->fresh()->admins_notified_at)->not->toBeNull();
    });

    it('asks only the admins who can open it to turn a repository back on, and all of them to connect a new one', function () {
        $admins = fn (RepositoryAccessResult $result): array => app(RepositoryCardPublisher::class)->adminsFor($result)->modelKeys();

        expect($admins(new RepositoryAccessResult(false, 'x', RepositoryAccessResult::INACTIVE, repositorySlug: 'acme/mine')))->toBe([$this->admin->id])
            ->and($admins(new RepositoryAccessResult(false, 'x', RepositoryAccessResult::NOT_IN_YAK)))->toHaveCount(2);
    });
});
