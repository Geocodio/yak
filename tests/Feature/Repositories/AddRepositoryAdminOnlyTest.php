<?php

use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use Illuminate\Support\Facades\Http;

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

it('preselects the GitHub repository named in the link and carries the thread along', function () {
    $keyPair = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_pkey_export($keyPair, $privateKey);
    config()->set('yak.channels.github.app_id', '999');
    config()->set('yak.channels.github.private_key', $privateKey);
    config()->set('yak.channels.github.installation_id', 42);
    Http::fake(installationFakes(['contents' => 'read'], ['acme/docs'], withTokens: true));

    $this->actingAs($this->admin)->get('/repos/create?repo=acme/docs&thread=abc123')->assertInertia(fn ($page) => $page
        ->where('prefill.repo.fullName', 'acme/docs')
        ->where('prefill.repo.defaultBranch', 'main')
        ->where('prefill.thread', 'abc123'));
});

it('returns to the thread the link came from after saving, and to the settings without one', function () {
    $thread = Thread::factory()->create(['visibility' => 'team']);
    $payload = ['name' => 'docs', 'git_url' => 'https://github.com/acme/docs.git', 'default_branch' => 'main', 'ci_system' => 'none'];

    $this->actingAs($this->admin)->post('/repos', [...$payload, 'thread' => $thread->public_id])->assertRedirect(route('threads.show', $thread));
    $this->actingAs($this->admin)->post('/repos', [...$payload, 'name' => 'lib'])->assertRedirect();

    expect(Repository::query()->whereIn('slug', ['docs', 'lib'])->orWhere('name', 'docs')->orWhere('name', 'lib')->count())->toBe(2);
});
