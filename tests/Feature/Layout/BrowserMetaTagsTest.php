<?php

use App\Models\User;

beforeEach(function () {
    $this->actingAs(User::factory()->create());
});

it('hands the browser the Reverb app key only when broadcasting runs on Reverb', function (string $driver, bool $isSent) {
    config(['broadcasting.default' => $driver, 'broadcasting.connections.reverb.key' => 'public-app-key']);

    $response = $this->get(route('threads.new'))->assertOk();

    $isSent
        ? $response->assertSee('<meta name="yak-reverb-key" content="public-app-key">', false)
        : $response->assertDontSee('yak-reverb-key', false);
})->with([
    'Reverb' => ['reverb', true],
    'no broadcasting' => ['null', false],
]);

it('hands the browser the Sentry settings only when a DSN is set', function (?string $dsn) {
    config(['sentry.frontend_dsn' => $dsn, 'sentry.release' => 'abc123']);

    $response = $this->get(route('threads.new'))->assertOk();

    $dsn === null
        ? $response->assertDontSee('yak-sentry', false)
        : $response->assertSee('<meta name="yak-sentry-dsn" content="https://key@o1.ingest.sentry.io/2">', false)
            ->assertSee('<meta name="yak-sentry-environment" content="testing">', false)
            ->assertSee('<meta name="yak-sentry-release" content="abc123">', false);
})->with([
    'with a DSN' => ['https://key@o1.ingest.sentry.io/2'],
    'without one' => [null],
]);
