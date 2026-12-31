<?php

use App\Ai\Agents\RepoRoutingAgent;
use App\Models\Repository;
use App\Services\RepoRouter;
use Laravel\Ai\Ai;

beforeEach(function (): void {
    config(['ai.providers.anthropic.key' => 'sk-ant-test']);
});

it('picks the most likely repository only when the model is confident and names one of the list', function (array $probabilities, ?string $expected) {
    $candidates = [];
    foreach ($probabilities as $slug => $probability) {
        $candidates[] = ['slug' => $slug, 'probability' => $probability];
    }
    Ai::fakeAgent(RepoRoutingAgent::class, [['candidates' => $candidates]]);
    $repositories = collect([
        Repository::factory()->create(['slug' => 'repo-a']),
        Repository::factory()->create(['slug' => 'repo-b']),
    ]);

    expect((new RepoRouter)->route('pricing audit', $repositories)?->slug)->toBe($expected);
})->with([
    'the best one, not the first' => [['repo-a' => 10, 'repo-b' => 85], 'repo-b'],
    'exactly at the threshold' => [['repo-b' => 30, 'repo-a' => 70], 'repo-a'],
    'just below the threshold' => [['repo-a' => 69, 'repo-b' => 31], null],
    'no candidates' => [[], null],
    'a repository that is not in the list' => [['elsewhere' => 90], null],
]);

it('does not ask the model without an API key or without repositories', function (string $key, bool $hasRepository) {
    config(['ai.providers.anthropic.key' => $key]);
    Ai::fakeAgent(RepoRoutingAgent::class, [['candidates' => [['slug' => 'repo-a', 'probability' => 90]]]]);
    $repositories = collect($hasRepository ? [Repository::factory()->create(['slug' => 'repo-a'])] : []);

    expect((new RepoRouter)->route('fix the deployer', $repositories))->toBeNull();
    RepoRoutingAgent::assertNeverPrompted();
})->with([
    'no key' => ['', true],
    'no repositories' => ['sk-ant-test', false],
]);

it('returns nothing when the model call fails', function () {
    Ai::fakeAgent(RepoRoutingAgent::class, fn () => throw new RuntimeException('API down'));

    expect((new RepoRouter)->route('do the thing', collect([Repository::factory()->create()])))->toBeNull();
});

it('shows the model the task and what is known about each repository', function () {
    Ai::fakeAgent(RepoRoutingAgent::class, [['candidates' => []]]);
    $repositories = collect([
        Repository::factory()->default()->create(['slug' => 'acme/billing', 'description' => 'Customer billing service', 'notes' => 'Uses Stripe webhooks']),
        Repository::factory()->create(['slug' => 'acme/web', 'description' => null, 'notes' => null]),
    ]);

    (new RepoRouter)->route('fix the signup flow', $repositories);

    RepoRoutingAgent::assertPrompted(fn ($prompt): bool => str_contains($prompt->prompt, "- acme/billing (default): Customer billing service | Uses Stripe webhooks\n- acme/web\n")
        && str_contains($prompt->prompt, "Task description:\nfix the signup flow"));
});

it('describes a repository with the description from its .yak/config.yml', function () {
    Ai::fakeAgent(RepoRoutingAgent::class, [['candidates' => []]]);
    fakeYakFiles(['config.yml' => "version: 1\ndescription: Billing service from the file\n"]);

    (new RepoRouter)->route('fix an invoice bug', collect([Repository::factory()->create(['description' => 'Stored description'])]));

    RepoRoutingAgent::assertPrompted(fn ($prompt): bool => str_contains($prompt->prompt, 'Billing service from the file')
        && ! str_contains($prompt->prompt, 'Stored description'));
});
