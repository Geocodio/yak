<?php

use App\Events\NeedsYouChangedBroadcast;
use App\Models\ClaudeAccount;
use App\Models\Device;
use App\Models\DevicePushToken;
use App\Services\Push\PullRequestPush;
use App\Services\Push\PushPayloadFactory;

it('has an installable manifest whose icons exist', function (): void {
    $public = __DIR__ . '/../../../public';
    $manifest = json_decode(file_get_contents("{$public}/site.webmanifest"), true, flags: JSON_THROW_ON_ERROR);
    $icons = collect($manifest['icons']);

    expect($manifest)->toMatchArray(['id' => '/', 'display' => 'standalone', 'lang' => 'en', 'categories' => ['developer', 'productivity'], 'prefer_related_applications' => false])
        ->and($icons->pluck('sizes'))->toContain('192x192', '512x512')
        ->and($icons->where('purpose', 'maskable'))->not->toBeEmpty();

    foreach ($icons as $icon) {
        expect($public . '/' . ltrim($icon['src'], '/'))->toBeFile();
    }
});

it('has a service worker that handles push and clicks and caches nothing', function (): void {
    $worker = file_get_contents(__DIR__ . '/../../../public/sw.js');

    expect($worker)->toContain("addEventListener('push'")
        ->toContain("addEventListener('notificationclick'")
        ->not->toContain("addEventListener('fetch'")
        ->not->toContain("\u{2014}");
});

it('keeps the web push library behind the push services', function (): void {
    $offenders = [];
    $app = __DIR__ . '/../../../app';

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($app, FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->getExtension() === 'php' && ! str_contains($file->getPathname(), '/Services/Push/') && preg_match('/WebPushChannel|WebPushMessage/', file_get_contents($file->getPathname()))) {
            $offenders[] = $file->getPathname();
        }
    }

    expect($offenders)->toBe([]);
});

it('builds an account payload that carries the account and the problem only', function (): void {
    $factory = (new ReflectionClass(PushPayloadFactory::class))->newInstanceWithoutConstructor();
    $account = (new ClaudeAccount)->forceFill(['id' => 7, 'name' => 'Work account']);

    expect($factory->forAccount($account, 'Needs sign-in'))->toBe([
        'title' => 'Work account', 'body' => 'Needs sign-in', 'url' => '/settings/claude-accounts', 'tag' => 'account-7', 'event' => 'account', 'kind' => 'account', 'id' => null,
    ]);
});

it('tells a Mac that its needs-you rows changed without sending data', function (): void {
    $event = new NeedsYouChangedBroadcast((new Device)->forceFill(['id' => 12]));

    expect($event->broadcastAs())->toBe('needs-you.changed')
        ->and($event->broadcastWith())->toBe([])
        ->and($event->broadcastOn()[0]->name)->toBe('private-desktop.12');
});

it('never serializes a push token', function (): void {
    $token = new DevicePushToken(['token' => 'a1a1a1']);

    expect($token->toArray())->not->toHaveKey('token')
        ->and($token->toJson())->not->toContain('a1a1a1');
});

it('has no push for passing CI', function (): void {
    expect(method_exists(PullRequestPush::class, 'ciPassed'))->toBeFalse();
});
