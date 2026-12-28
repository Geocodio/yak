<?php

use App\Channels\GitHub\AppService;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    $keyPair = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_pkey_export($keyPair, $privateKey);

    config()->set('yak.channels.github.app_id', '12345');
    config()->set('yak.channels.github.private_key', $privateKey);
});

it('asks GitHub for the permissions of an installation once in ten minutes', function () {
    Http::fake(['api.github.com/app/installations/99999' => Http::response(['permissions' => ['contents' => 'write', 'workflows' => 'write']])]);
    $github = app(AppService::class);

    expect($github->installationPermissions(99999))->toBe(['contents' => 'write', 'workflows' => 'write'])
        ->and($github->installationPermissions(99999))->toBe(['contents' => 'write', 'workflows' => 'write']);
    Http::assertSentCount(1);

    $this->travel(11)->minutes();
    $github->installationPermissions(99999);

    Http::assertSentCount(2);
});
