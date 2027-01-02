<?php

use App\Channels\Drone\BuildScanner;
use App\Models\Repository;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    config()->set('yak.channels.drone', ['url' => 'https://drone.example.com', 'token' => 'test-token']);
    $this->repository = Repository::factory()->create(['slug' => 'acme/app', 'ci_system' => 'drone']);
});

function droneBuild(int $number, string $status, int $minutesAgo = 0, array $more = []): array
{
    return [...['number' => $number, 'status' => $status, 'started' => now()->subMinutes($minutesAgo)->timestamp, 'link' => "https://drone.example.com/acme/app/{$number}"], ...$more];
}

it('reads the failed tests from the failed steps of recent failed builds on every branch', function (): void {
    $api = 'drone.example.com/api/repos/acme/app/builds';
    Http::fake([
        $api => Http::response([
            droneBuild(100, 'failure', 60, ['source' => 'feature/foo', 'after' => 'sha-100']),
            droneBuild(99, 'success', 60),
            droneBuild(98, 'failure', 49 * 60),
        ]),
        "{$api}/100" => Http::response(['stages' => [['number' => 2, 'steps' => [['number' => 1, 'status' => 'success'], ['number' => 19, 'status' => 'failure']]]]]),
        "{$api}/100/logs/2/19" => Http::response([
            ['out' => 'Build step "deploy" FAILED'],
            ['out' => "   \e[41;1m FAILED \e[49;22m \e[1mTests\\LoginTest\e[22m \e[90m>\e[39m it logs in"],
            ['out' => '  AssertionError: expected true'],
            ['out' => 'Tests:    1 failed, 8 skipped, 64 passed'],
            ['out' => 'FAILED pipeline'],
        ]),
    ]);

    $failures = app(BuildScanner::class)->getRecentFailures($this->repository, 48);

    expect($failures)->toHaveCount(1)
        ->and($failures[0]->testName)->toBe('Tests\\LoginTest > it logs in')
        ->and($failures[0]->output)->toContain('AssertionError')->not->toContain('Tests:')
        ->and($failures[0]->buildId)->toBe('100')
        ->and($failures[0]->buildUrl)->toBe('https://drone.example.com/acme/app/100')
        ->and($failures[0]->branch)->toBe('feature/foo')
        ->and($failures[0]->commitSha)->toBe('sha-100');
    // A request without a fake answer fails the test, so these three are all of them.
    Http::assertSentCount(3);
    Http::assertSent(fn (Request $request): bool => $request->url() === "https://{$api}" && $request->hasHeader('Authorization', 'Bearer test-token'));
});

it('takes the newest build of the branch from the push on, with a minute of grace', function (array $builds, ?string $id): void {
    Http::fake(['drone.example.com/api/repos/acme/app/builds?branch=yak%2Fabc' => Http::response(array_map(fn (array $build): array => droneBuild($build[0], 'success', $build[1]), $builds))]);

    $result = app(BuildScanner::class)->pollBranchStatus($this->repository, 'yak/abc', now());

    expect($result?->externalId)->toBe($id);
})->with([
    'no build' => [[], null],
    'only one of an earlier push' => [[[9, 10]], null],
    'one within the grace' => [[[9, 1]], '9'],
    'the newest of two' => [[[10, 1], [11, 0]], '11'],
]);

it('answers only for a finished build, with the logs of a failed one', function (string $status, ?bool $passed): void {
    $api = 'drone.example.com/api/repos/acme/app/builds';
    Http::fake([
        "{$api}?branch=*" => Http::response([droneBuild(12, $status, more: ['after' => 'sha-12'])]),
        "{$api}/12" => Http::response(['stages' => [['number' => 1, 'steps' => [['number' => 5, 'status' => 'failure']]]]]),
        "{$api}/12/logs/1/5" => Http::response([['out' => 'it broke']]),
    ]);

    $result = app(BuildScanner::class)->pollBranchStatus($this->repository, 'yak/abc', now());

    if ($passed === null) {
        expect($result)->toBeNull();

        return;
    }
    expect($result->passed)->toBe($passed)
        ->and($result->externalId)->toBe('12')
        ->and($result->repository)->toBe('acme/app')
        ->and($result->commitSha)->toBe('sha-12')
        ->and($result->metadata)->toBe(['build_url' => 'https://drone.example.com/acme/app/12'])
        ->and($result->output)->toBe($passed ? null : "it broke\n");
})->with([
    ['running', null], ['skipped', null], ['success', true],
    ['failure', false], ['error', false], ['killed', false], ['declined', false],
]);

it('throws the status when Drone refuses the list of builds', function (Closure $read): void {
    Http::fake(['drone.example.com/*' => Http::response(['message' => 'Unauthorized'], 401)]);

    expect(fn () => $read(app(BuildScanner::class), $this->repository))->toThrow(RequestException::class, 'status code 401');
})->with([
    'scan' => [fn (BuildScanner $scanner, Repository $repository) => $scanner->getRecentFailures($repository, 48)],
    'poll' => [fn (BuildScanner $scanner, Repository $repository) => $scanner->pollBranchStatus($repository, 'yak/abc', now())],
]);
