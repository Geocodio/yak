<?php

use App\Enums\RepositoryPermission;
use App\Models\Repository;
use App\Models\User;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

test('a review of a repository that the person cannot open answers like a missing one', function (string $method, string $name, array $parameters = [], array $payload = []): void {
    Queue::fake();
    config(['yak.channels.github.installation_id' => 7]);
    askGitHubWhoOpensRepositories();
    $secret = Repository::factory()->create(['slug' => 'acme/secret']);
    $member = User::factory()->create();
    $stranger = User::factory()->create();
    letOpen($secret, RepositoryPermission::Write, $member);
    letOpen(Repository::factory()->create(['slug' => 'acme/open']), RepositoryPermission::Write, $stranger);

    $this->actingAs($member)->getJson(route('reviews.questions.index', ['repoSlug' => 'acme/secret', 'number' => 7]))->assertOk();

    $answers = collect(['acme/secret', 'acme/missing'])->map(fn (string $slug) => $this->actingAs($stranger)
        ->json($method, route("reviews.{$name}", ['repoSlug' => $slug, 'number' => 7, ...$parameters]), $payload)
        ->assertNotFound()->json('message'));

    expect($answers[0])->toBe($answers[1]);
    Queue::assertNothingPushed();
})->with([
    ['GET', 'show'],
    ['GET', 'files', ['head' => str_repeat('a', 40), 'base' => 'main']],
    ['GET', 'tree', ['head' => str_repeat('a', 40)]],
    ['GET', 'content', ['head' => str_repeat('a', 40), 'path' => 'app/Remind.php']],
    ['GET', 'questions.index'],
    ['POST', 'questions.store', [], ['question' => 'Why?', 'place' => 'all', 'send_key' => (string) Str::uuid()]],
    ['PUT', 'comments.save', ['comment' => (string) Str::uuid()], ['body' => 'Rename this.', 'place' => 'code:app/Remind.php:RIGHT:4', 'head_sha' => str_repeat('a', 40)]],
    ['DELETE', 'comments.delete', ['comment' => (string) Str::uuid()]],
    ['GET', 'app.show'],
    ['POST', 'app.open'],
    ['POST', 'app.restart'],
    ['GET', 'app.frame'],
    ['POST', 'app.terminal-sessions.store', [], ['side' => 'head']],
    ['POST', 'app.choose', [], ['set' => 1, 'key' => 'one', 'side' => 'head']],
    ['POST', 'app.cases.store', [], ['request' => 'An empty cart']],
    ['DELETE', 'app.cases.destroy', ['set' => 1]],
    ['POST', 'app.fix'],
    ['POST', 'video.record'],
]);
