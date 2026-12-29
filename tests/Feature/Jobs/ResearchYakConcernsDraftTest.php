<?php

use App\Enums\TaskStatus;
use App\Models\YakTask;
use App\Services\ConcernsDraft;
use App\Services\RepositoryConfigParser;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

require_once __DIR__ . '/../../Support/FinishTurnHelpers.php';

beforeEach(function (): void {
    Storage::fake('local');
    Storage::fake('artifacts');
    Queue::fake();
});

/** @param list<array<string, mixed>> $concerns */
function mediaConcernsDraft(array $concerns, int $pullRequestStatus = 201): YakTask
{
    // The branch does not exist yet, so GitHub has nothing to compare.
    fakeGithubConfigPullRequestApi($pullRequestStatus, ['api.github.com/repos/acme/api/compare/*' => Http::response(['message' => 'Not Found'], 404)]);

    return researchTurn(
        "```json\n" . json_encode(['concerns' => $concerns]) . "\n```",
        ['source' => 'cli', 'context' => json_encode(['risk_profile_draft' => true])],
        ['slug' => 'pr-concerns', 'github_full_name' => 'acme/api', 'default_branch' => 'main'],
        revisionShell(str_repeat('b', 40)),
    );
}

/** @return array<string, string> */
function mediaConcern(string $name = 'Customer charges', string $approval = 'always_human'): array
{
    return ['name' => $name, 'approval' => $approval, 'description' => 'What customers are charged.'];
}

function mediaConcernsPullRequests(): int
{
    return Http::recorded(fn (Request $request): bool => $request->method() === 'POST' && str_ends_with($request->url(), '/pulls'))->count();
}

/** The one pull request the draft opened. */
function mediaConcernsPullRequest(): Request
{
    return Http::recorded(fn (Request $request): bool => $request->method() === 'POST' && str_ends_with($request->url(), '/pulls'))->sole()[0];
}

it('opens a pull request whose file parses as version 2 and whose body a name cannot inject into', function (): void {
    fakeYakFiles([]);

    $task = mediaConcernsDraft([mediaConcern(), mediaConcern("x\n## Approved", 'when_tested')]);

    $pullRequest = mediaConcernsPullRequest();
    expect($task->status)->toBe(TaskStatus::Success)
        ->and($task->result_summary)->toContain('Risk concerns PR: https://github.com/acme/api/pull/12')
        ->and($pullRequest['head'])->toBe('yak/risk-profile')
        ->and($pullRequest['title'])->toBe('Add Yak risk concerns')
        ->and($pullRequest['body'])->toContain('Merging approves them.', str_repeat('b', 7), '| Customer charges | Added, **always_human** |')
        ->not->toContain("\n## Approved");

    $blob = Http::recorded(fn (Request $request): bool => str_ends_with($request->url(), '/git/blobs'))->sole()[0];
    $parsed = (new RepositoryConfigParser)->parse('risk-profile.yml', $blob['content']);

    expect($parsed['errors'])->toBe([])
        ->and($parsed['data']['version'])->toBe(2)
        ->and($parsed['data']['concerns'][0])->toBe(mediaConcern())
        ->and($parsed['data']['concerns'])->toHaveCount(2);
});

it('lists changed and removed concerns when a concerns file exists', function (): void {
    fakeYakFiles(['risk-profile.yml' => concernsYaml()]);

    mediaConcernsDraft([mediaConcern('Customer charges and Stripe writes', 'when_tested')]);

    expect(mediaConcernsPullRequest()['title'])->toBe('Update Yak risk concerns')
        ->and(mediaConcernsPullRequest()['body'])->toContain(
            '| Customer charges and Stripe writes | Changed, always_human to **when_tested** |',
            '| Usage metering and credit accounting | Removed |',
        );
});

it('says there are no concern changes when the draft matches the file', function (): void {
    fakeYakFiles(['risk-profile.yml' => "version: 2\nconcerns:\n  - name: Customer charges\n    approval: always_human\n    description: What customers are charged.\n"]);

    mediaConcernsDraft([mediaConcern()]);

    expect(mediaConcernsPullRequest()['body'])->toContain("| --- | --- |\n| No concern changes | |");
});

it('opens no pull request for a rejected draft and says why', function (): void {
    fakeYakFiles([]);

    $task = mediaConcernsDraft([mediaConcern() + ['paths' => ['app/**']]]);

    expect($task->status)->toBe(TaskStatus::Success)
        ->and($task->result_summary)->toContain('No risk concerns PR was opened', '"paths"')
        ->and(mediaConcernsPullRequests())->toBe(0);
});

it('accepts one to eight concerns with a known approval tier only', function (): void {
    expect(ConcernsDraft::parse(json_encode(['concerns' => [mediaConcern(approval: 'when_tested')]])))->toHaveCount(1)
        ->and(ConcernsDraft::parse(json_encode(['concerns' => array_map(fn (int $number): array => mediaConcern("c{$number}"), range(1, 8))])))->toHaveCount(8)
        ->and(fn () => ConcernsDraft::parse(json_encode(['concerns' => [mediaConcern(approval: 'never')]])))->toThrow(RuntimeException::class);
});

it('opens no pull request when .yak/ could not be read', function (): void {
    // The default test double answers every read of .yak/ with "unavailable".
    $task = mediaConcernsDraft([mediaConcern()]);

    expect($task->result_summary)->toContain('No risk concerns PR was opened: Yak could not read `.yak/` from GitHub.')
        ->and(mediaConcernsPullRequests())->toBe(0);
});

it('notes a failed pull request call in the summary', function (): void {
    fakeYakFiles([]);

    expect(mediaConcernsDraft([mediaConcern()], 500)->result_summary)->toContain('Could not open the risk concerns PR');
});
