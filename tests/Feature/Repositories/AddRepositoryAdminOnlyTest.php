<?php

use App\Http\Controllers\Repositories\GitHubRepoSearchController;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    $this->admin = User::factory()->create(['is_admin' => true]);
    $this->member = User::factory()->create(['is_admin' => false]);
});

it('keeps the add-repository form and its GitHub lookups from members', function (string $method, string $uri) {
    Http::fake();

    $this->actingAs($this->member)->call($method, $uri)->assertForbidden();
})->with([
    ['GET', '/repos/create'],
    ['POST', '/repos'],
    ['POST', '/repos/bulk'],
    ['GET', '/repos/adding'],
    ['GET', '/repos/github-search'],
    ['GET', '/repos/github-detect?full_name=acme/docs'],
]);

it('lets an admin open the form and the lookups', function () {
    Http::fake();

    $this->actingAs($this->admin)->get('/repos/create')->assertOk();
    $this->actingAs($this->admin)->getJson('/repos/github-detect?full_name=')->assertOk();
});

it('tells the list page whether the viewer may add a repository', function (bool $isAdmin) {
    $this->actingAs($isAdmin ? $this->admin : $this->member)->get('/repos')->assertInertia(fn ($page) => $page->where('canAdd', $isAdmin));
})->with([true, false]);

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
    $item = fn (string $name, int $id): array => ['selected_github_repo' => "acme/{$name}", 'selected_github_repo_id' => $id, 'name' => $name, 'default_branch' => 'main', 'ci_system' => 'none'];

    $this->actingAs($this->admin)->post('/repos/bulk', ['thread' => $thread->public_id, 'repositories' => [$item('one', 1), $item('two', 2)]])
        ->assertRedirect(route('threads.show', $thread));
    expect(Repository::query()->whereIn('slug', ['acme/one', 'acme/two'])->count())->toBe(2);
});

it('returns to the thread the link came from after saving, and to the settings without one', function () {
    $thread = Thread::factory()->create(['visibility' => 'team']);
    $payload = ['name' => 'docs', 'git_url' => 'https://github.com/acme/docs.git', 'default_branch' => 'main', 'ci_system' => 'none'];

    $this->actingAs($this->admin)->post('/repos', [...$payload, 'thread' => $thread->public_id])->assertRedirect(route('threads.show', $thread));
    $this->actingAs($this->admin)->post('/repos', [...$payload, 'name' => 'lib'])->assertRedirect();

    expect(Repository::query()->whereIn('slug', ['docs', 'lib'])->orWhere('name', 'docs')->orWhere('name', 'lib')->count())->toBe(2);
});

it('keeps every change to an existing repository from members', function (string $method, string $uri) {
    Http::fake();
    $repository = Repository::factory()->create(['slug' => 'acme-docs']);

    $this->actingAs($this->member)->call($method, str_replace('{r}', $repository->slug, $uri))->assertForbidden();
})->with([
    ['PATCH', '/repos/{r}'],
    ['DELETE', '/repos/{r}'],
    ['POST', '/repos/{r}/toggle-active'],
    ['POST', '/repos/{r}/rerun-setup'],
    ['POST', '/repos/{r}/config/refresh'],
    ['POST', '/repos/{r}/config/migrate'],
    ['POST', '/repos/{r}/review-open-prs'],
    ['POST', '/repos/{r}/concerns/draft'],
    ['POST', '/repos/{r}/rebuild-deployments'],
    ['PUT', '/repos/{r}/manifest'],
    ['PUT', '/repos/{r}/approvals'],
    ['POST', '/repos/{r}/approvals/check'],
    ['POST', '/repos/{r}/approvals/review/1'],
    ['POST', '/repos/{r}/dataset/enable'],
    ['POST', '/repos/{r}/sentry-alerts/retry'],
]);

it('lets an admin past the gate of an existing repository and tells a member the settings are read-only', function () {
    Http::fake();
    $repository = Repository::factory()->create(['slug' => 'acme-docs']);

    expect($this->actingAs($this->admin)->patch("/repos/{$repository->slug}", [])->status())->not->toBe(403);
    $this->actingAs($this->admin)->get("/repos/{$repository->slug}/edit")->assertInertia(fn ($page) => $page->where('header.canEdit', true));
    $this->actingAs($this->member)->get("/repos/{$repository->slug}/edit")->assertOk()->assertInertia(fn ($page) => $page->where('header.canEdit', false));
});

it('finds the exact repository however many others share its name', function () {
    $keyPair = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_pkey_export($keyPair, $privateKey);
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
