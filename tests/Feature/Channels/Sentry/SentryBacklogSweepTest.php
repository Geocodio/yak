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

function backlogIssue(string $id, int $count, string $title = 'TypeError in checkout'): array
{
    return ['id' => $id, 'title' => $title, 'culprit' => 'app/checkout.js', 'permalink' => "https://acme.sentry.io/issues/{$id}/", 'level' => 'error', 'count' => (string) $count];
}

/**
 * @param  array<string, list<array<string, mixed>>>  $pagesByProject  project id => issues, in one page unless the second argument splits it
 */
function fakeBacklog(array $issuesByProjectId, ?array $secondPage = null): void
{
    Http::fake(function (Request $request) use ($issuesByProjectId, $secondPage) {
        $url = $request->url();

        if (str_contains($url, '/organizations/acme/projects/')) {
            return Http::response([['id' => '11', 'slug' => 'backend', 'name' => 'Backend'], ['id' => '12', 'slug' => 'worker', 'name' => 'Worker']]);
        }

        if (str_contains($url, '/events/latest/')) {
            return Http::response(['entries' => [['type' => 'exception', 'data' => ['values' => [['stacktrace' => ['frames' => [['filename' => 'app/checkout.js', 'function' => 'pay', 'lineno' => 9]]]]]]]]]);
        }

        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        if (isset($query['cursor']) && $secondPage !== null) {
            return Http::response($secondPage);
        }

        return Http::response($issuesByProjectId[$query['project']] ?? [], 200, $secondPage !== null && $query['project'] === '11' && ! isset($query['cursor']) ? ['Link' => '<https://x>; rel="next"; results="true"; cursor="0:100:0"'] : []);
    });
}

beforeEach(function () {
    ClaudeAccount::factory()->system()->create(['is_default' => true]);
    configureSentryAlerts();
    Queue::fake();
    $this->repository = linkedRepository(['sentry_projects' => ['backend', 'worker'], 'sentry_policy' => ['dailyLimit' => 2]]);
});

it('starts threads up to the daily limit, most frequent first across projects', function () {
    fakeBacklog(['11' => [backlogIssue('1', 50), backlogIssue('2', 5)], '12' => [backlogIssue('3', 30), backlogIssue('4', 6)]]);

    app(SentryBacklogSweep::class)->sweep($this->repository);

    expect(YakTask::where('source', 'sentry')->orderBy('id')->pluck('external_id')->all())->toBe(['1', '3'])
        ->and(YakTask::first()->description)->toContain('app/checkout.js:9 in pay')
        ->and(Observation::where('kind', 'sentry.backlog_swept')->sole()->metadata['started'])->toBe(2);
});

it('counts the threads already started today and skips issues that already have a task', function () {
    YakTask::factory()->create(['source' => 'sentry', 'repo' => $this->repository->slug, 'external_id' => '1']);
    fakeBacklog(['11' => [backlogIssue('1', 50), backlogIssue('2', 5)], '12' => [backlogIssue('3', 30)]]);

    app(SentryBacklogSweep::class)->sweep($this->repository);

    // The limit is 2, one is started today (issue 1), so one more starts: the next most frequent without a task.
    expect(YakTask::where('source', 'sentry')->pluck('external_id')->sort()->values()->all())->toBe(['1', '3']);
});

it('reads a second page only when the first does not fill the limit', function () {
    $this->repository->update(['sentry_policy' => ['dailyLimit' => 3]]);
    fakeBacklog(['11' => [backlogIssue('1', 90), backlogIssue('2', 80)], '12' => []], [backlogIssue('3', 70)]);

    app(SentryBacklogSweep::class)->sweep($this->repository);

    expect(YakTask::where('source', 'sentry')->count())->toBe(3);
});

it('does not read a second page when the first fills the limit', function () {
    fakeBacklog(['11' => [backlogIssue('1', 90), backlogIssue('2', 80)], '12' => []], [backlogIssue('3', 70)]);

    app(SentryBacklogSweep::class)->sweep($this->repository);

    expect(YakTask::where('source', 'sentry')->count())->toBe(2)
        ->and(Http::recorded()->filter(fn (array $pair) => str_contains($pair[0]->url(), 'cursor=')))->toHaveCount(0);
});

it('asks Sentry for the issues that pass the policy', function () {
    fakeBacklog(['11' => [], '12' => []]);

    app(SentryBacklogSweep::class)->sweep($this->repository);

    $request = Http::recorded()->first(fn (array $pair) => str_contains($pair[0]->url(), '/issues/'))[0];
    parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
    expect($query['query'])->toBe('is:unresolved level:[error,fatal] timesSeen:>=5 lastSeen:-1d')->and($query['sort'])->toBe('freq')->and($query['project'])->toBe('11');
});

it('does nothing when the repository leaves the backlog out or the job is off', function () {
    fakeBacklog(['11' => [backlogIssue('1', 50)]]);
    $this->repository->update(['sentry_policy' => ['includeBacklog' => false]]);
    app(SentryBacklogSweep::class)->sweep($this->repository->fresh());

    $this->repository->update(['sentry_policy' => null]);
    app(BuiltInAutomations::class)->switch(BuiltInAutomation::SentryIssues, false);
    app(SentryBacklogSweep::class)->sweep($this->repository->fresh());

    Http::assertNothingSent();
    expect(YakTask::count())->toBe(0);
});

it('sweeps every linked repository from the scheduled job', function () {
    fakeBacklog(['11' => [backlogIssue('1', 50)]]);

    (new SweepSentryBacklogJob)->handle(app(SentryBacklogSweep::class));

    expect(YakTask::where('source', 'sentry')->count())->toBe(1);
});

it('holds the sweep to the runs a day of the Sentry job, not to the older Sentry policy limit', function () {
    $this->repository->update(['sentry_policy' => ['dailyLimit' => 5]]);
    app(BuiltInAutomations::class)->row(BuiltInAutomation::SentryIssues)->update(['guardrails' => ['runs_per_day' => 1]]);
    fakeBacklog(['11' => [backlogIssue('1', 50), backlogIssue('2', 5)], '12' => []]);

    app(SentryBacklogSweep::class)->sweep($this->repository);

    expect(YakTask::where('source', 'sentry')->pluck('external_id')->all())->toBe(['1']);
});

it('skips filtered and covered issues without an observation of their own and counts them in the sweep', function () {
    YakTask::factory()->create(['source' => 'sentry', 'repo' => $this->repository->slug, 'external_id' => '1']);
    $this->repository->update(['sentry_policy' => ['dailyLimit' => 5]]);
    $csp = backlogIssue('2', 40, 'Blocked by CSP');
    $csp['culprit'] = 'script-src-elem';
    fakeBacklog(['11' => [backlogIssue('1', 50), $csp, backlogIssue('3', 5)], '12' => []]);

    app(SentryBacklogSweep::class)->sweep($this->repository);

    expect(YakTask::where('source', 'sentry')->pluck('external_id')->sort()->values()->all())->toBe(['1', '3'])
        ->and(Observation::whereIn('kind', ['sentry.duplicate', 'sentry.csp_violation'])->count())->toBe(0)
        ->and(Observation::where('kind', 'sentry.backlog_swept')->sole()->metadata['skipped'])->toBe(2);
});

it('starts a thread for an issue whose latest event has no stack trace', function () {
    $this->repository->update(['sentry_policy' => ['dailyLimit' => 1]]);
    Http::fake(function (Request $request) {
        $url = $request->url();

        return match (true) {
            str_contains($url, '/projects/') => Http::response([['id' => '11', 'slug' => 'backend', 'name' => 'Backend']]),
            str_contains($url, '/events/latest/') => Http::response(['entries' => [['type' => 'message', 'data' => []], ['type' => 'csp', 'data' => []], ['type' => 'request', 'data' => []]]]),
            default => Http::response([backlogIssue('1', 50)]),
        };
    });

    app(SentryBacklogSweep::class)->sweep($this->repository);

    expect(YakTask::where('external_id', '1')->sole()->description)->not->toContain('Stacktrace');
});
