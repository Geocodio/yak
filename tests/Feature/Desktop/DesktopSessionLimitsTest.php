<?php

use App\Http\Middleware\EnsureNotDesktopSession;
use App\Models\User;
use App\Models\UserEmailAddress;
use Inertia\Inertia;
use Inertia\Testing\AssertableInertia;

require_once __DIR__ . '/../../Support/DeviceHelpers.php';

beforeEach(function (): void {
    $this->withoutVite();
    $this->file = captureYakLog();
    [$this->device, $headers] = macWithHeaders();
    $this->person = $this->device->user;
    redeemDesktopCode(mintDesktopCode($headers))->assertStatus(303);
    asDesktopWebView();
    $this->asBrowser = function (): void {
        $this->flushSession();
        app('auth')->forgetGuards();
        $this->flushHeaders();
        // The shared props of an earlier request would carry over inside one test process.
        Inertia::flushShared();
        $this->actingAs($this->person);
    };
});

it('refuses what hands out access that outlives the device, only in a session of a device', function (): void {
    $address = UserEmailAddress::factory()->create(['user_id' => $this->person->id]);
    $routes = [
        ['post', '/device/approve'],
        ['post', '/settings/devices/pairing-codes'],
        ['post', '/settings/ssh-keys'],
        ['post', '/settings/notifications/devices'],
        ['post', '/settings/profile/email-addresses'],
        ['post', "/settings/profile/email-addresses/{$address->id}/resend"],
        ['get', '/settings/github/connect'],
        ['get', '/settings/github/callback'],
    ];

    foreach ($routes as [$method, $uri]) {
        file_put_contents($this->file, '');
        $this->{$method}($uri, [])->assertForbidden();

        expect((string) file_get_contents($this->file))->toContain('desktop_session.action_refused')->toContain('"route"');
    }

    ($this->asBrowser)();

    foreach ($routes as [$method, $uri]) {
        expect($this->{$method}($uri, [])->status())->not->toBe(403);
    }
});

it('tells the pages that the session is one of a device', function (): void {
    $pages = ['/device' => 'Device/Approve', '/settings/devices' => 'Settings/Devices', '/settings/ssh-keys' => 'Settings/SshKeys', '/settings/profile' => 'Settings/Profile', '/settings/notifications' => 'Settings/Notifications'];

    foreach ($pages as $uri => $component) {
        $this->get($uri)->assertInertia(fn (AssertableInertia $page) => $page->component($component)->where('isDesktopSession', true));
    }

    ($this->asBrowser)();

    foreach ($pages as $uri => $component) {
        Inertia::flushShared();
        $this->get($uri)->assertInertia(fn (AssertableInertia $page) => $page->component($component)->missing('isDesktopSession'));
    }
});

it('saves a name but never another sign-in email in a session of a device', function (): void {
    $email = $this->person->email;

    foreach (['someone-else@example.test', strtoupper($email)] as $changed) {
        $this->patch('/settings/profile', ['name' => 'Changed', 'email' => $changed])->assertForbidden()->assertSee(EnsureNotDesktopSession::MESSAGE);
    }

    expect($this->person->fresh())->email->toBe($email)->name->toBe('Test Person')
        ->and((string) file_get_contents($this->file))->toContain('desktop_session.action_refused')->toContain('profile.update');

    $this->patch('/settings/profile', ['name' => 'Name'])->assertSessionHasErrors('email');
    $this->patch('/settings/profile', ['name' => 'Spaced Name', 'email' => "  {$email}  "])->assertRedirect('/settings/profile');
    expect($this->person->fresh())->name->toBe('Spaced Name')->email->toBe($email);

    ($this->asBrowser)();
    $this->patch('/settings/profile', ['name' => 'Name', 'email' => 'changed@example.test'])->assertRedirect('/settings/profile');
    expect($this->person->fresh()->email)->toBe('changed@example.test');
});

it('leaves a normal browser session alone', function (): void {
    ($this->asBrowser)();
    $this->actingAs(User::factory()->create())->get('/settings/devices')->assertOk();
});
