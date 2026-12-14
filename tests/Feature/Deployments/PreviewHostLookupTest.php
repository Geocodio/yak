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

it('splits an app host on its last double dash', function () {
    Thread::factory()->create(['preview_hostname' => 't-abc1234567.yak.example.com']);

    $resolved = PreviewHost::resolve('T-ABC1234567--api.yak.example.com:443');

    expect($resolved->baseHostname)->toBe('t-abc1234567.yak.example.com')->and($resolved->app)->toBe('api');
    expect(PreviewHost::resolve('t-abc1234567.yak.example.com')->app)->toBeNull();
});

it('prefers an exact match for stored hostnames that contain a double dash', function () {
    BranchDeployment::factory()->create(['hostname' => 'repo--feature.yak.example.com']);

    $resolved = PreviewHost::resolve('repo--feature.yak.example.com');

    expect($resolved->baseHostname)->toBe('repo--feature.yak.example.com')->and($resolved->app)->toBeNull();
});

it('returns null for an unknown host and builds app hostnames', function () {
    expect(PreviewHost::resolve('nothing--api.yak.example.com'))->toBeNull();
    expect(PreviewHost::appHostname('t-abc.yak.example.com', 'api'))->toBe('t-abc--api.yak.example.com');
    expect(PreviewHost::appHostname('t-abc.yak.example.com', null))->toBe('t-abc.yak.example.com');
});

it('treats an app host as a thread host with access rules intact', function () {
    $thread = Thread::factory()->create(['preview_hostname' => 't-abc1234567.yak.example.com']);
    $host = 't-abc1234567--api.yak.example.com';

    expect(app(ThreadPreviewHosts::class)->isThreadHost($host))->toBeTrue();
    expect(app(ThreadPreviewHosts::class)->threadForHost($host)?->is($thread))->toBeTrue();
    expect(app(PreviewAccess::class)->targetKind($host))->toBe('thread');
});

it('recognises a deployment app host', function () {
    BranchDeployment::factory()->create(['hostname' => 'repo-main.yak.example.com']);

    expect(app(PreviewAccess::class)->targetKind('repo-main--api.yak.example.com'))->toBe('deployment');
});

it('answers mayEnter and cookieIsHidden for an app host exactly like its base host', function () {
    $world = VisibilityWorld::build();
    $world->thread->update(['preview_hostname' => 't-hidden1234.yak.example.com']);
    $access = app(PreviewAccess::class);

    $hosts = [
        'thread' => ['t-hidden1234.yak.example.com', 't-hidden1234--api.yak.example.com'],
        'deployment' => [VisibilityWorld::HOSTNAME, 'private-preview--api.test'],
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

        expect($access->refusesShareCredentials($appHost))->toBe($access->refusesShareCredentials($base))->toBeTrue();
    }
});
