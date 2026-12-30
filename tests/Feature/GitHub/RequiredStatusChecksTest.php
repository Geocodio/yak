<?php

use App\Channels\GitHub\AppService;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    configureFakeGitHubApp();
});

/** @param list<array<string, mixed>> $rules */
function fakeProtectedBranch(Response|PromiseInterface $branch, array $rules = []): void
{
    Http::fake(gitHubTokenFake() + [
        'api.github.com/repos/acme/app/branches/main' => $branch,
        'api.github.com/repos/acme/app/rules/branches/main' => Http::response($rules),
    ]);
}

/** @param array<string, mixed> $protection */
function protectionSummary(array $protection): PromiseInterface
{
    return Http::response(['name' => 'main', 'protection' => $protection]);
}

/** @return array{present: bool, names: list<string>} */
function readRequiredChecks(): array
{
    return app(AppService::class)->requiredStatusChecks(1, 'acme/app', 'main');
}

it('reads the required checks from the branch protection summary, without the protection endpoint', function (array $required, array $names) {
    fakeProtectedBranch(protectionSummary(['enabled' => true, 'required_status_checks' => ['enforcement_level' => 'non_admins'] + $required]));

    expect(readRequiredChecks())->toBe(['present' => true, 'names' => $names])
        ->and(app(AppService::class)->hasRequiredStatusChecks(1, 'acme/app', 'main'))->toBeTrue();
    Http::assertNotSent(fn (Request $request): bool => str_ends_with($request->url(), '/protection'));
})->with([
    'checks only' => [['checks' => [['context' => 'ci', 'app_id' => 1]], 'contexts' => []], ['ci']],
    'contexts only' => [['checks' => [], 'contexts' => ['ci']], ['ci']],
    'both, each name once' => [['checks' => [['context' => 'tests'], ['context' => 'lint']], 'contexts' => ['tests', 'build']], ['tests', 'lint', 'build']],
]);

it('finds no required checks when protection lists none, is off or is disabled', function (array $protection) {
    fakeProtectedBranch(protectionSummary($protection));

    expect(app(AppService::class)->hasRequiredStatusChecks(1, 'acme/app', 'main'))->toBeFalse();
})->with([
    'empty lists' => [['enabled' => true, 'required_status_checks' => ['enforcement_level' => 'everyone', 'checks' => [], 'contexts' => []]]],
    'enforcement off' => [['enabled' => true, 'required_status_checks' => ['enforcement_level' => 'off', 'checks' => [['context' => 'ci']], 'contexts' => ['ci']]]],
    'disabled' => [['enabled' => false, 'required_status_checks' => ['enforcement_level' => 'non_admins', 'checks' => [['context' => 'ci']]]]],
    'no protection' => [[]],
]);

it('takes the required checks of a ruleset', function (array $rules, array $expected) {
    fakeProtectedBranch(protectionSummary(['enabled' => false]), $rules);

    expect(readRequiredChecks())->toBe($expected);
})->with([
    'with checks' => [[['type' => 'required_status_checks', 'parameters' => ['required_status_checks' => [['context' => 'ci']]]]], ['present' => true, 'names' => ['ci']]],
    'without checks' => [[['type' => 'required_status_checks', 'parameters' => ['required_status_checks' => []]], ['type' => 'deletion']], ['present' => false, 'names' => []]],
]);

it('treats a missing branch as no checks', function () {
    fakeProtectedBranch(Http::response(['message' => 'Branch not found'], 404));

    expect(readRequiredChecks())->toBe(['present' => false, 'names' => []]);
});

it('throws when the branch cannot be read', function (int $status) {
    fakeProtectedBranch(Http::response(['message' => 'Resource not accessible by integration'], $status));

    readRequiredChecks();
})->with([403, 500])->throws(RequestException::class);
