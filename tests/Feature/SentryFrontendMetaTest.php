<?php

use App\Models\User;

it('hands the browser SDK its DSN, environment and release when a DSN is configured', function () {
    config(['sentry.frontend_dsn' => 'https://key@o1.ingest.sentry.io/2', 'sentry.release' => 'abc123']);

    $this->actingAs(User::factory()->create())
        ->get(route('threads.new'))
        ->assertOk()
        ->assertSee('<meta name="yak-sentry-dsn" content="https://key@o1.ingest.sentry.io/2">', false)
        ->assertSee('<meta name="yak-sentry-environment" content="testing">', false)
        ->assertSee('<meta name="yak-sentry-release" content="abc123">', false);
});

it('leaves the Sentry tags out when no DSN is configured', function () {
    config(['sentry.frontend_dsn' => null, 'sentry.release' => 'abc123']);

    $this->actingAs(User::factory()->create())
        ->get(route('threads.new'))
        ->assertOk()
        ->assertDontSee('yak-sentry', false);
});
