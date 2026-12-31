<?php

use App\Channels\Sentry\SentryBacklogSweep;
use App\Enums\BuiltInAutomation;
use App\Jobs\SweepSentryBacklogJob;
use App\Models\ClaudeAccount;
use App\Models\Observation;
use App\Models\YakTask;
use App\Services\Automations\BuiltInAutomations;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/helpers.php';

function backlogIssue(string $id, int $count, array $overrides = []): array
{
    return ['id' => $id, 'title' => 'TypeError in checkout', 'culprit' => 'app/checkout.js', 'permalink' => "https://acme.sentry.io/issues/{$id}/", 'level' => 'error', 'count' => (string) $count, ...$overrides];
}

/**
 * Project 11 is `backend`, project 12 is `worker`. A second page, when given, follows the first page of `backend`.
 *
 * @param  array<string, list<array<string, mixed>>>  $issuesByProjectId
 * @param  list<array<string, mixed>>|null  $secondPage
 */
function fakeBacklog(array $issuesByProjectId, ?array $secondPage = null, string $entryType = 'exception'): void
{
    Http::fake(function (Request $request) use ($issuesByProjectId, $secondPage, $entryType) {
        $url = $request->url();

        if (str_contains($url, '/organizations/acme/projects/')) {
            return Http::response([['id' => '11', 'slug' => 'backend', 'name' => 'Backend'], ['id' => '12', 'slug' => 'worker', 'name' => 'Worker']]);
        }

        if (str_contains($url, '/events/latest/')) {
            return Http::response(['entries' => [['type' => $entryType, 'data' => ['values' => [['stacktrace' => ['frames' => [['filename' => 'app/checkout.js', 'function' => 'pay', 'lineno' => 9]]]]]]]]]);
        }

        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        if (isset($query['cursor'])) {
            return Http::response($secondPage ?? []);
        }

        $next = $secondPage !== null && $query['project'] === '11' ? ['Link' => '<https://x>; rel="next"; results="true"; cursor="0:100:0"'] : [];

        return Http::response($issuesByProjectId[$query['project']] ?? [], 200, $next);
    });
}

/** @return list<string> the Sentry issues that have a thread */
function sweptIssueIds(): array
{
    return YakTask::where('source', 'sentry')->orderBy('id')->pluck('external_id')->all();
}

beforeEach(function () {
    ClaudeAccount::factory()->system()->create(['is_default' => true]);
    configureSentryAlerts();
    Queue::fake();
    $this->repository = linkedRepository(['sentry_projects' => ['backend', 'worker'], 'sentry_policy' => ['dailyLimit' => 2]]);
});

it('starts threads for issues that pass the policy, most frequent first, up to the daily limit', function () {
    fakeBacklog(['11' => [backlogIssue('1', 50), backlogIssue('2', 5)], '12' => [backlogIssue('3', 30), backlogIssue('4', 6)]], [backlogIssue('5', 4)]);

    app(SentryBacklogSweep::class)->sweep($this->repository);

    expect(sweptIssueIds())->toBe(['1', '3'])
        ->and(YakTask::first()->description)->toContain('app/checkout.js:9 in pay')
        ->and(Observation::where('kind', 'sentry.backlog_swept')->sole()->metadata['started'])->toBe(2);

    parse_str((string) parse_url(sentrySent('GET', '/issues/?')[0]->url(), PHP_URL_QUERY), $query);
    expect($query['query'])->toBe('is:unresolved level:[error,fatal] timesSeen:>=5 lastSeen:-1d')
        ->and($query['sort'])->toBe('freq')
        ->and($query['project'])->toBe('11')
        ->and(sentrySent('GET', 'cursor='))->toHaveCount(0);
});

it('reads the next page when the first does not fill the limit', function () {
    $this->repository->update(['sentry_policy' => ['dailyLimit' => 3]]);
    fakeBacklog(['11' => [backlogIssue('1', 90), backlogIssue('2', 80)]], [backlogIssue('3', 70)]);

    app(SentryBacklogSweep::class)->sweep($this->repository);

    expect(sweptIssueIds())->toBe(['1', '2', '3']);
});

it('counts the threads already started today and counts filtered and covered issues as skipped', function () {
    YakTask::factory()->create(['source' => 'sentry', 'repo' => $this->repository->slug, 'external_id' => '1']);
    $csp = backlogIssue('2', 40, ['culprit' => 'script-src-elem']);
    fakeBacklog(['11' => [backlogIssue('1', 50), $csp, backlogIssue('3', 5)], '12' => [backlogIssue('4', 3)]]);

    app(SentryBacklogSweep::class)->sweep($this->repository);

    expect(sweptIssueIds())->toBe(['1', '3'])
        ->and(Observation::whereIn('kind', ['sentry.duplicate', 'sentry.csp_violation'])->count())->toBe(0)
        ->and(Observation::where('kind', 'sentry.backlog_swept')->sole()->metadata['skipped'])->toBe(2);
});

it('sends nothing to Sentry when the backlog is not wanted', function (Closure $stop) {
    Http::fake();
    $stop($this->repository);

    app(SentryBacklogSweep::class)->sweep($this->repository->fresh());

    Http::assertNothingSent();
    expect(YakTask::count())->toBe(0);
})->with([
    'the repository leaves the backlog out' => [fn ($repository) => $repository->update(['sentry_policy' => ['includeBacklog' => false]])],
    'the job is off' => [fn () => app(BuiltInAutomations::class)->switch(BuiltInAutomation::SentryIssues, false)],
    'the repository is inactive' => [fn ($repository) => $repository->update(['is_active' => false])],
    'no token' => [fn () => config(['yak.channels.sentry.auth_token' => ''])],
]);

it('sweeps every linked repository from the scheduled job', function () {
    fakeBacklog(['11' => [backlogIssue('1', 50)]]);

    (new SweepSentryBacklogJob)->handle(app(SentryBacklogSweep::class));

    expect(sweptIssueIds())->toBe(['1']);
});

it('holds the sweep to the runs a day of the Sentry job, not to the older Sentry policy limit', function () {
    $this->repository->update(['sentry_policy' => ['dailyLimit' => 5]]);
    app(BuiltInAutomations::class)->row(BuiltInAutomation::SentryIssues)->update(['guardrails' => ['runs_per_day' => 1]]);
    fakeBacklog(['11' => [backlogIssue('1', 50), backlogIssue('2', 5)]]);

    app(SentryBacklogSweep::class)->sweep($this->repository);

    expect(sweptIssueIds())->toBe(['1']);
});

it('starts a thread for an issue whose latest event has no stack trace', function () {
    fakeBacklog(['11' => [backlogIssue('1', 50)]], entryType: 'message');

    app(SentryBacklogSweep::class)->sweep($this->repository);

    expect(YakTask::where('external_id', '1')->sole()->description)->not->toContain('Stacktrace');
});
