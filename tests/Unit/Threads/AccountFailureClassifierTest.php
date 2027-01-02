<?php

use App\Enums\ThreadBlockReason;
use App\Services\ClaudeAccounts\AccountFailure;
use App\Services\ClaudeAccounts\AccountFailureClassifier;
use App\Services\ClaudeAccounts\AccountFailureKind;
use Carbon\CarbonImmutable;

it('classifies failure lines and leaves the others alone', function (array $line, ?AccountFailureKind $kind) {
    expect((new AccountFailureClassifier)->classify($line)?->kind)->toBe($kind);
})->with([
    'assistant authentication_failed' => [['type' => 'assistant', 'error' => 'authentication_failed'], AccountFailureKind::AuthFailed],
    'assistant 401' => [['type' => 'assistant', 'api_error_status' => 401], AccountFailureKind::AuthFailed],
    'error result 401' => [['type' => 'result', 'is_error' => true, 'api_error_status' => 401], AccountFailureKind::AuthFailed],
    'assistant usage limit' => [['type' => 'assistant', 'api_error_status' => 429, 'api_error' => 'usage_limit_reached'], AccountFailureKind::UsageLimit],
    'result usage limit' => [['type' => 'result', 'subtype' => 'success', 'is_error' => true, 'api_error_status' => 429, 'api_error' => 'usage_limit_reached'], AccountFailureKind::UsageLimit],
    'assistant transient 429' => [['type' => 'assistant', 'api_error_status' => 429], AccountFailureKind::TransientRateLimit],
    'result transient 429' => [['type' => 'result', 'subtype' => 'success', 'is_error' => true, 'api_error_status' => 429], AccountFailureKind::TransientRateLimit],
    'result 403 from the auth proxy' => [['type' => 'result', 'subtype' => 'success', 'is_error' => true, 'api_error_status' => 403, 'api_error' => 'request_forbidden'], AccountFailureKind::ProxyRejected],
    'assistant 403 labelled authentication_failed' => [['type' => 'assistant', 'error' => 'authentication_failed', 'api_error_status' => 403, 'api_error' => 'request_forbidden'], AccountFailureKind::ProxyRejected],
    'api retry 429' => [['type' => 'system', 'subtype' => 'api_retry', 'error_status' => 429, 'api_error_status' => 429], null],
    'api retry 401' => [['type' => 'system', 'subtype' => 'api_retry', 'error_status' => 401, 'error' => 'authentication_failed'], null],
    'success result' => [['type' => 'result', 'subtype' => 'success', 'is_error' => false, 'result' => 'done'], null],
    'success result with 429 and no error' => [['type' => 'result', 'subtype' => 'success', 'api_error_status' => 429], null],
    'error result without status' => [['type' => 'result', 'is_error' => true, 'subtype' => 'error_during_execution'], null],
    'assistant text' => [['type' => 'assistant', 'message' => ['content' => []]], null],
    'unknown 500' => [['type' => 'result', 'is_error' => true, 'api_error_status' => 500], null],
    'command lifecycle' => [['type' => 'command_lifecycle', 'state' => 'started'], null],
]);

it('reads the reset time, type and utilisation of a rejected rate limit only', function () {
    $event = fn (array $info) => ['type' => 'rate_limit_event', 'rate_limit_info' => ['status' => 'rejected', 'resetsAt' => 1794136119, 'rateLimitType' => 'five_hour', ...$info]];
    $parsed = AccountFailureClassifier::rateLimitFrom($event([]));

    expect($parsed['resetsAt']->getTimestamp())->toBe(1794136119)
        ->and($parsed['type'])->toBe('five_hour')
        ->and($parsed['utilisation'])->toBeNull()
        ->and(AccountFailureClassifier::rateLimitFrom($event(['utilization' => 0.97]))['utilisation'])->toBe(0.97)
        ->and(AccountFailureClassifier::rateLimitFrom($event(['status' => 'allowed'])))->toBeNull()
        ->and(AccountFailureClassifier::rateLimitFrom(['type' => 'system']))->toBeNull();
});

it('classifies recorded streams', function (string $fixture, array $expected) {
    $classifier = new AccountFailureClassifier;
    $kinds = [];

    foreach (runnerStreamLines($fixture) as $line) {
        if (($kind = $classifier->classify($line)?->kind) !== null) {
            $kinds[] = [$line['type'], $kind];
        }
    }

    expect(array_values(array_unique($kinds, SORT_REGULAR)))->toBe($expected);
})->with([
    'usage limit' => ['usage-limit', [['assistant', AccountFailureKind::UsageLimit], ['result', AccountFailureKind::UsageLimit]]],
    'transient 429' => ['transient-429', [['assistant', AccountFailureKind::TransientRateLimit], ['result', AccountFailureKind::TransientRateLimit]]],
    'natural turn end' => ['natural-turn-end', []],
    'compaction' => ['compaction', []],
    'steer in grace window' => ['steer-in-grace-window', []],
]);

it('finds only an authentication failure in the recorded failed sign-in', function () {
    $classifier = new AccountFailureClassifier;
    $kinds = collect(runnerStreamLines('authentication-failed'))->map(fn ($line) => $classifier->classify($line)?->kind)->filter()->unique()->values()->all();

    expect($kinds)->toBe([AccountFailureKind::AuthFailed]);
});

it('reads the rejected rate limit of the recorded usage limit', function () {
    $rejected = collect(runnerStreamLines('usage-limit'))->map(AccountFailureClassifier::rateLimitFrom(...))->filter()->first();

    expect($rejected['resetsAt']->getTimestamp())->toBe(1794136119)
        ->and($rejected['type'])->toBe('five_hour');
});

it('blocks a thread for a failed sign-in and a usage limit only', function (AccountFailureKind $kind, ?ThreadBlockReason $reason) {
    expect($kind->blockReason())->toBe($reason)
        ->and((new AccountFailure($kind))->isBlocking())->toBe($reason !== null);
})->with([
    [AccountFailureKind::AuthFailed, ThreadBlockReason::AccountInvalid],
    [AccountFailureKind::UsageLimit, ThreadBlockReason::UsageLimit],
    [AccountFailureKind::TransientRateLimit, null],
]);

it('adds the rate limit to a copy of a failure', function () {
    $original = new AccountFailure(AccountFailureKind::UsageLimit);
    $resetsAt = CarbonImmutable::parse('2026-11-11 12:00:00');

    $updated = $original->withRateLimit($resetsAt, 'five_hour');

    expect($original->resetsAt)->toBeNull()
        ->and($updated->kind)->toBe(AccountFailureKind::UsageLimit)
        ->and($updated->resetsAt)->toBe($resetsAt)
        ->and($updated->rateLimitType)->toBe('five_hour');
});
