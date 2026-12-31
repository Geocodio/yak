<?php

use App\Models\BranchDeployment;
use App\Models\Thread;
use App\Services\PreviewAccess;
use App\Services\Threads\Preview\ThreadPreviewHosts;
use App\Support\PreviewHost;
use Tests\Support\VisibilityWorld;

beforeEach(function () {
    config(['yak.deployments.hostname_suffix' => 'yak.example.com']);
});

it('splits an app host on its last double dash, unless the whole host is stored', function () {
    Thread::factory()->create(['preview_hostname' => 't-abc1234567.yak.example.com']);
    BranchDeployment::factory()->create(['hostname' => 'repo--feature.yak.example.com']);
    $split = fn (string $host): ?array => ($resolved = PreviewHost::resolve($host)) === null ? null : [$resolved->baseHostname, $resolved->app];

    expect($split('T-ABC1234567--api.yak.example.com:443'))->toBe(['t-abc1234567.yak.example.com', 'api'])
        ->and($split('t-abc1234567.yak.example.com'))->toBe(['t-abc1234567.yak.example.com', null])
        ->and($split('repo--feature.yak.example.com'))->toBe(['repo--feature.yak.example.com', null])
        ->and($split('repo--feature--api.yak.example.com'))->toBe(['repo--feature.yak.example.com', 'api'])
        ->and($split('nothing--api.yak.example.com'))->toBeNull()
        ->and($split('t-abc1234567--.yak.example.com'))->toBeNull()
        ->and($split('localhost'))->toBeNull();
});

it('builds app hostnames that fit a DNS label of 63 characters', function () {
    expect(PreviewHost::appHostname('t-abc.yak.example.com', 'api'))->toBe('t-abc--api.yak.example.com')
        ->and(PreviewHost::appHostname('t-abc.yak.example.com', null))->toBe('t-abc.yak.example.com')
        ->and(PreviewHost::appHostnameFits('t-abc.yak.example.com', str_repeat('a', 56)))->toBeTrue()
        ->and(PreviewHost::appHostnameFits('t-abc.yak.example.com', str_repeat('a', 57)))->toBeFalse();
});

it('gives an app host the thread or deployment of its base host', function () {
    $thread = Thread::factory()->create(['preview_hostname' => 't-abc1234567.yak.example.com']);
    BranchDeployment::factory()->create(['hostname' => 'repo-main.yak.example.com']);
    $host = 't-abc1234567--api.yak.example.com';

    expect(app(ThreadPreviewHosts::class)->isThreadHost($host))->toBeTrue()
        ->and(app(ThreadPreviewHosts::class)->threadForHost($host)?->is($thread))->toBeTrue()
        ->and(app(PreviewAccess::class)->targetKind($host))->toBe('thread')
        ->and(app(PreviewAccess::class)->targetKind('repo-main--api.yak.example.com'))->toBe('deployment');
});

it('lets the same people into an app host as into its base host', function () {
    $world = VisibilityWorld::build();
    $world->thread->update(['preview_hostname' => 't-hidden1234.yak.example.com']);
    $access = app(PreviewAccess::class);

    $hosts = [
        ['t-hidden1234.yak.example.com', 't-hidden1234--api.yak.example.com'],
        [VisibilityWorld::HOSTNAME, 'private-preview--api.test'],
    ];

    foreach ($hosts as [$base, $appHost]) {
        foreach (['owner' => true, 'other' => false, 'admin' => false] as $person => $allowed) {
            $userId = $world->{$person}->id;

            expect($access->mayEnter($base, $userId))->toBe($allowed)
                ->and($access->mayEnter($appHost, $userId))->toBe($allowed)
                ->and($access->cookieIsHidden($appHost, previewCookie($appHost, $userId)))->toBe(! $allowed)
                ->and($access->cookieIsHidden($base, previewCookie($base, $userId)))->toBe(! $allowed)
                ->and($access->verifyCookie($appHost, previewCookie($appHost, $userId)))->toBe($allowed);
        }

        expect($access->refusesShareCredentials($base))->toBeTrue()
            ->and($access->refusesShareCredentials($appHost))->toBeTrue();
    }
});
