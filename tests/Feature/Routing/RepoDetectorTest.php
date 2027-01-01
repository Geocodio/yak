<?php

use App\Ai\Agents\RepoRoutingAgent;
use App\DataTransferObjects\RepoDetectionResult;
use App\DataTransferObjects\TaskDescription;
use App\Enums\RepositoryPermission;
use App\Models\Repository;
use App\Models\User;
use App\Services\RepoDetector;
use Laravel\Ai\Ai;

/** @param  array<string, mixed>  $metadata */
function detectedRepository(string $channel, string $body = 'Fix the thing', ?string $repository = null, array $metadata = []): RepoDetectionResult
{
    return (new RepoDetector)->detect(new TaskDescription(
        title: 'Fix bug',
        body: $body,
        channel: $channel,
        externalId: 'EXT-1',
        repository: $repository,
        metadata: $metadata,
    ));
}

/** @return list<string> */
function detectedSlugs(RepoDetectionResult $result): array
{
    return $result->repositories->pluck('slug')->sort()->values()->all();
}

it('takes the repository that the request names, ahead of a Sentry mapping and the default', function (?string $field, string $body, string $expected) {
    Repository::factory()->create(['slug' => 'named']);
    Repository::factory()->create(['slug' => 'flagged']);
    Repository::factory()->create(['slug' => 'mapped', 'sentry_projects' => ['backend-prod']]);
    Repository::factory()->default()->create(['slug' => 'fallback']);

    $result = detectedRepository('sentry', $body, $field, ['sentry_project' => 'backend-prod']);

    expect(detectedSlugs($result))->toBe([$expected])
        ->and($result->isNamed)->toBeTrue()
        ->and($result->needsClarification)->toBeFalse()
        ->and($result->isSingleRepo())->toBeTrue()
        ->and($result->isMultiRepo())->toBeFalse();
})->with([
    'the field that the channel filled' => ['named', 'Fix the bug', 'named'],
    'a --repo= flag in the text' => [null, 'Fix the login bug --repo=flagged', 'flagged'],
]);

it('uses the repository mapped to the Sentry project, ahead of the default', function () {
    Repository::factory()->create(['slug' => 'mapped', 'sentry_projects' => ['backend-prod']]);
    Repository::factory()->default()->create(['slug' => 'fallback']);

    $result = detectedRepository('sentry', metadata: ['sentry_project' => 'backend-prod']);

    expect(detectedSlugs($result))->toBe(['mapped'])
        ->and($result->isNamed)->toBeFalse();
});

it('never picks an inactive repository, named or mapped', function (?string $field, array $metadata) {
    Repository::factory()->inactive()->create(['slug' => 'archived', 'sentry_projects' => ['archived-prod']]);
    Repository::factory()->create(['slug' => 'other']);
    Repository::factory()->default()->create(['slug' => 'fallback']);

    expect(detectedSlugs(detectedRepository('sentry', repository: $field, metadata: $metadata)))->toBe(['fallback']);
})->with([
    'named' => ['archived', []],
    'mapped to its Sentry project' => [null, ['sentry_project' => 'archived-prod']],
]);

it('uses the only active repository without asking', function () {
    Repository::factory()->create(['slug' => 'only']);
    Repository::factory()->inactive()->create(['slug' => 'archived']);

    $result = detectedRepository('slack');

    expect(detectedSlugs($result))->toBe(['only'])
        ->and($result->needsClarification)->toBeFalse();
});

it('asks which repository was meant on channels that can answer, even when there is a default', function (string $channel) {
    Repository::factory()->create(['slug' => 'app']);
    Repository::factory()->default()->create(['slug' => 'api']);

    $result = detectedRepository($channel);

    expect($result->resolved)->toBeFalse()
        ->and($result->needsClarification)->toBeTrue()
        ->and($result->options->pluck('slug')->sort()->values()->all())->toBe(['api', 'app']);
})->with(['slack', 'linear', 'email']);

it('falls back to the default on a channel that cannot answer, and gives up without one', function (bool $hasDefault) {
    Repository::factory()->create(['slug' => 'app']);
    Repository::factory()->create(['slug' => 'api', 'is_default' => $hasDefault]);

    $result = detectedRepository('sentry');

    expect(detectedSlugs($result))->toBe($hasDefault ? ['api'] : [])
        ->and($result->resolved)->toBe($hasDefault)
        ->and($result->needsClarification)->toBeFalse();
})->with(['with a default' => true, 'without one' => false]);

it('lets the router choose from the text before it asks', function () {
    config(['ai.providers.anthropic.key' => 'sk-ant-test']);
    Ai::fakeAgent(RepoRoutingAgent::class, [['candidates' => [['slug' => 'acme/deployer', 'probability' => 90]]]]);
    Repository::factory()->create(['slug' => 'acme/api']);
    Repository::factory()->create(['slug' => 'acme/deployer']);

    $result = detectedRepository('slack', 'Add confetti to the deployment screen');

    expect(detectedSlugs($result))->toBe(['acme/deployer'])
        ->and($result->needsClarification)->toBeFalse();
});

it('takes every repository that the text mentions', function () {
    Repository::factory()->create(['slug' => 'app']);
    Repository::factory()->create(['slug' => 'api']);
    Repository::factory()->create(['slug' => 'docs']);

    $result = detectedRepository('slack', 'audit cron jobs across app and api');

    expect(detectedSlugs($result))->toBe(['api', 'app'])
        ->and($result->isMultiRepo())->toBeTrue()
        ->and($result->isSingleRepo())->toBeFalse();
});

it('neither resolves nor asks when there is no repository', function () {
    $result = detectedRepository('slack');

    expect($result->resolved)->toBeFalse()
        ->and($result->needsClarification)->toBeFalse();
});

it('does not ask back about a named repository that is inactive when only one other is left', function () {
    Repository::factory()->inactive()->create(['slug' => 'archived']);
    Repository::factory()->create(['slug' => 'other']);

    expect(detectedSlugs(detectedRepository('linear', repository: 'archived')))->toBe(['other']);
});

it('offers and picks only repositories that the person can open', function () {
    askGitHubWhoOpensRepositories();
    $asker = User::factory()->create();
    letOpen(Repository::factory()->create(['slug' => 'open']), RepositoryPermission::Read, $asker);
    Repository::factory()->create(['slug' => 'closed']);

    $result = (new RepoDetector)->detect(new TaskDescription('Fix bug', 'Fix it in closed and open --repo=closed', 'sentry', 'EXT-1'), $asker);

    expect(detectedSlugs($result))->toBe([])
        ->and($result->notFound)->toBe('closed')
        ->and(RepoDetector::activeSlugsFor($asker))->toBe(['open']);
});
