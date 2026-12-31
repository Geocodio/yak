<?php

use App\Enums\TaskMode;
use App\Models\GitHubInstallationToken;
use App\Models\Repository;
use App\Models\User;
use App\Models\YakTask;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    $this->actingAs(User::factory()->create());
    config()->set('yak.channels.github.installation_id', 99999);
    GitHubInstallationToken::factory()->create(['installation_id' => 99999, 'expires_at' => now()->addHour()]);
    Repository::factory()->create(['slug' => 'acme/app', 'github_full_name' => 'acme/app']);
    $this->asset = 'f38ea4ee-97ce-48fc-a48e-a049c20f7cd4';
    $this->task = YakTask::factory()->create([
        'mode' => TaskMode::Review,
        'repo' => 'acme/app',
        'context' => json_encode(['pr_number' => 42, 'body' => "![shot](https://github.com/user-attachments/assets/{$this->asset})"]),
    ]);
});

function tasksG6FakeImage(string $asset, string $bytes, string $type, string $query = 'jwt=abc'): void
{
    Http::fake([
        'api.github.com/markdown' => Http::response("<p><img src=\"https://private-user-images.githubusercontent.com/1/2-{$asset}.png?{$query}\" alt=\"shot\"></p>"),
        'private-user-images.githubusercontent.com/*' => Http::response($bytes, 200, ['Content-Type' => $type]),
    ]);
}

it('streams the signed image of the stored body and serves a repeat from a text-only cache entry', function () {
    $bytes = "\x89PNG\r\n\x1a\n\x00binary";
    tasksG6FakeImage($this->asset, $bytes, 'image/png', 'jwt=abc&amp;x=1');
    $url = route('tasks.pr-images.show', [$this->task, $this->asset]);

    $this->get($url)->assertOk()->assertHeader('Content-Type', 'image/png')->assertContent($bytes);

    Http::assertSent(fn ($request) => $request->url() === 'https://api.github.com/markdown'
        && $request['context'] === 'acme/app'
        && str_contains($request['text'], $this->asset));
    Http::assertSent(fn ($request) => str_ends_with($request->url(), '?jwt=abc&x=1'));

    $cached = Cache::get("pr-image:{$this->task->id}:" . sha1($this->asset));
    expect(mb_check_encoding(serialize($cached), 'UTF-8'))->toBeTrue();
    $this->get($url)->assertOk()->assertContent($bytes);
    Http::assertSentCount(2);
});

it('answers 404 without asking GitHub for an asset outside the body or a task that is not a review', function () {
    $fix = YakTask::factory()->create(['mode' => TaskMode::Fix, 'repo' => 'acme/app', 'context' => $this->task->context]);
    $orphan = YakTask::factory()->create(['mode' => TaskMode::Review, 'repo' => 'gone/repo', 'context' => $this->task->context]);

    $this->get(route('tasks.pr-images.show', [$this->task, '00000000-0000-0000-0000-000000000000']))->assertNotFound();
    $this->get(route('tasks.pr-images.show', [$fix, $this->asset]))->assertNotFound();
    $this->get(route('tasks.pr-images.show', [$orphan, $this->asset]))->assertNotFound();

    Http::assertNothingSent();
});

it('answers 404 when the rendered body has no such image', function () {
    Http::fake(['api.github.com/markdown' => Http::response('<p>No images.</p>')]);

    $this->get(route('tasks.pr-images.show', [$this->task, $this->asset]))->assertNotFound();
});

it('refuses a response that is not an image', function () {
    tasksG6FakeImage($this->asset, '<script>', 'text/html');

    $this->get(route('tasks.pr-images.show', [$this->task, $this->asset]))->assertNotFound();
});

it('shows no image to a person who cannot open the repository or is signed out', function () {
    askGitHubWhoOpensRepositories();
    Repository::query()->where('slug', 'acme/app')->update(['people_read_at' => now()]);
    $url = route('tasks.pr-images.show', [$this->task, $this->asset]);

    $this->get($url)->assertNotFound();
    auth()->logout();
    $this->get($url)->assertRedirect(route('login'));
    Http::assertNothingSent();
});
