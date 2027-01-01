<?php

use App\Enums\ThreadSandboxState;
use App\Models\ClaudeAccount;
use App\Models\Thread;
use App\Services\Threads\AuthProxyPlaceholders;
use Illuminate\Support\Facades\Cache;

beforeEach(function () {
    $this->placeholders = new AuthProxyPlaceholders;
    $this->account = ClaudeAccount::factory()->create();
});

it('resolves a placeholder to its account from the bound container address only', function () {
    $forThread = $this->placeholders->issue(Thread::factory()->create(), $this->account, '10.100.0.5');
    $forRun = $this->placeholders->issue('run:42', $this->account, '10.100.0.6');

    expect($forThread)->toStartWith('yakph-')->toHaveLength(49)
        ->and($this->placeholders->resolve($forThread, '10.100.0.5')?->is($this->account))->toBeTrue()
        ->and($this->placeholders->resolve($forRun, '10.100.0.6')?->is($this->account))->toBeTrue()
        ->and($this->placeholders->resolve($forRun, '10.100.0.7'))->toBeNull()
        ->and($this->placeholders->resolve('yakph-nope', '10.100.0.6'))->toBeNull()
        ->and($this->placeholders->resolve(substr_replace($forRun, 'other-', 0, 6), '10.100.0.6'))->toBeNull();
});

it('stores neither the placeholder nor the secret', function () {
    $placeholder = $this->placeholders->issue('run:1', $this->account, '10.100.0.6');
    $store = Cache::store(config('yak.threads.placeholder_store'));

    $stored = $store->get('auth-proxy-placeholder:' . hash('sha256', $placeholder));

    expect($stored)->toBeArray()
        ->and($store->get('auth-proxy-placeholder:' . $placeholder))->toBeNull()
        ->and(json_encode($stored))->not->toContain($placeholder)
        ->and(json_encode($stored))->not->toContain($this->account->secret);
});

it('still resolves an invalid account and nothing once the account is deleted', function () {
    $this->account->update(['status' => 'invalid']);
    $placeholder = $this->placeholders->issue('run:1', $this->account, '10.100.0.6');

    expect($this->placeholders->resolve($placeholder, '10.100.0.6')?->is($this->account))->toBeTrue();

    $this->account->delete();
    expect($this->placeholders->resolve($placeholder, '10.100.0.6'))->toBeNull();
});

it('keeps one live placeholder per subject until it is revoked', function () {
    $thread = Thread::factory()->create();
    $first = $this->placeholders->issue($thread, $this->account, '10.100.0.6');
    $thread->forceFill(['runner_generation' => 1])->save();
    $second = $this->placeholders->issue($thread, $this->account, '10.100.0.6');
    $other = $this->placeholders->issue(Thread::factory()->create(), $this->account, '10.100.0.7');
    $run = $this->placeholders->issue('run:9', $this->account, '10.100.0.8');

    expect($this->placeholders->resolve($first, '10.100.0.6'))->toBeNull()
        ->and($this->placeholders->resolve($second, '10.100.0.6'))->not->toBeNull();

    $this->placeholders->revoke($thread);
    $this->placeholders->revoke('run:9');
    $this->placeholders->revoke('run:never');

    expect($this->placeholders->resolve($second, '10.100.0.6'))->toBeNull()
        ->and($this->placeholders->resolve($run, '10.100.0.8'))->toBeNull()
        ->and($this->placeholders->resolve($other, '10.100.0.7'))->not->toBeNull();
});

it('stops resolving once the thread is closed, its sandbox goes or it moves to another container', function (array $change) {
    $thread = Thread::factory()->create(['sandbox_container' => 'yak-thread-1', 'sandbox_state' => ThreadSandboxState::Running]);
    $placeholder = $this->placeholders->issue($thread, $this->account, '10.100.0.6');
    expect($this->placeholders->resolve($placeholder, '10.100.0.6'))->not->toBeNull();

    $thread->forceFill($change)->save();

    expect($this->placeholders->resolve($placeholder, '10.100.0.6'))->toBeNull();
})->with([
    'closed' => [['status' => 'closed']],
    'sandbox destroying' => [['sandbox_state' => 'destroying']],
    'sandbox destroyed' => [['sandbox_state' => 'destroyed']],
    'another container' => [['sandbox_container' => 'yak-thread-2']],
]);

it('expires a run placeholder after one turn wall clock plus ten minutes', function () {
    config(['yak.threads.turn_wall_clock_minutes' => 30]);
    $placeholder = $this->placeholders->issue('run:5', $this->account, '10.100.0.6');

    $this->travel(39)->minutes();
    expect($this->placeholders->resolve($placeholder, '10.100.0.6'))->not->toBeNull();

    $this->travel(2)->minutes();
    expect($this->placeholders->resolve($placeholder, '10.100.0.6'))->toBeNull();
});

it('resolves a validation placeholder from the listed validation addresses only', function () {
    config(['yak.threads.auth_proxy_validation_address' => '172.30.0.2, 172.30.0.3,172.30.0.4']);
    $placeholder = $this->placeholders->issue('validation-7', $this->account, AuthProxyPlaceholders::VALIDATION_BINDING);

    foreach (['172.30.0.2', '172.30.0.3', '172.30.0.4'] as $address) {
        expect($this->placeholders->resolve($placeholder, $address)?->is($this->account))->toBeTrue();
    }
    foreach (['172.30.0.5', '172.18.0.5', '127.0.0.1', ''] as $address) {
        expect($this->placeholders->resolve($placeholder, $address))->toBeNull();
    }
});

it('resolves no validation placeholder when no address is configured', function (?string $address) {
    config(['yak.threads.auth_proxy_validation_address' => $address]);
    $placeholder = $this->placeholders->issue('validation-7', $this->account, AuthProxyPlaceholders::VALIDATION_BINDING);

    expect($this->placeholders->resolve($placeholder, '172.30.0.2'))->toBeNull();
})->with([null, '']);

it('never resolves a thread placeholder through the validation address', function () {
    config(['yak.threads.auth_proxy_validation_address' => '172.30.0.2']);
    $sentinel = $this->placeholders->issue(Thread::factory()->create(), $this->account, AuthProxyPlaceholders::VALIDATION_BINDING);
    $bound = $this->placeholders->issue(Thread::factory()->create(), $this->account, '10.100.0.7');

    expect($this->placeholders->resolve($sentinel, '172.30.0.2'))->toBeNull()
        ->and($this->placeholders->resolve($bound, '172.30.0.2'))->toBeNull();
});

it('expires a validation placeholder after five minutes', function () {
    config(['yak.threads.auth_proxy_validation_address' => '172.30.0.2']);
    $this->freezeSecond();
    $placeholder = $this->placeholders->issue('validation-7', $this->account, AuthProxyPlaceholders::VALIDATION_BINDING);

    $this->travel(299)->seconds();
    expect($this->placeholders->resolve($placeholder, '172.30.0.2'))->not->toBeNull();

    $this->travel(2)->seconds();
    expect($this->placeholders->resolve($placeholder, '172.30.0.2'))->toBeNull();
});
