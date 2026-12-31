<?php

use App\Enums\DeviceKind;
use App\Models\Device;
use App\Models\User;
use App\Services\Devices\DeviceFlow;
use Illuminate\Support\Facades\RateLimiter;
use Inertia\Testing\AssertableInertia;

beforeEach(function (): void {
    $this->withoutVite();
    $this->user = User::factory()->create();
    $this->start = fn (array $facts = []) => app(DeviceFlow::class)->start($facts + ['name' => 'work-mac', 'os' => 'darwin', 'arch' => 'arm64', 'cli_version' => '0.4.2'], null)['authorization'];
    $this->page = function (array $query, array $props): void {
        $this->actingAs($this->user)->get(route('device.show', $query))->assertInertia(function (AssertableInertia $page) use ($props): void {
            $page->component('Device/Approve');

            foreach ($props as $key => $value) {
                $page->where($key, $value);
            }
        });
    };
});

it('sends a guest to the login page', function (): void {
    $this->get('/device?code=ABCD-EFGH')->assertRedirect(route('login'));
});

it('walks a person from the code entry to an approved device with the name they typed', function (): void {
    $authorization = ($this->start)();
    $code = $authorization->user_code;

    ($this->page)([], ['state' => 'enter']);
    ($this->page)(['code' => 'ZZZZ-ZZZZ'], ['state' => 'enter-error', 'code' => 'ZZZZ-ZZZZ']);
    ($this->page)(['code' => strtolower(str_replace('-', '', $code))], [
        'state' => 'confirm', 'code' => $code, 'name' => 'work-mac', 'kind' => 'computer', 'os' => 'darwin', 'arch' => 'arm64',
        'cli_version' => '0.4.2', 'email' => $this->user->email, 'requested_at' => $authorization->created_at->toIso8601String(),
    ]);

    $this->post(route('device.approve'), ['code' => $code, 'name' => "bad\x07name"])->assertSessionHasErrors('name');
    expect(Device::query()->count())->toBe(0);

    $this->post(route('device.approve'), ['code' => $code, 'name' => 'Home desktop'])->assertRedirect(route('device.show', ['code' => $code, 'result' => 'approved']));
    $this->post(route('device.approve'), ['code' => $code])->assertRedirect(route('device.show', ['code' => $code]));
    expect(Device::query()->sole())->name->toBe('Home desktop')->user_id->toBe($this->user->id);

    ($this->page)(['code' => $code, 'result' => 'approved'], ['state' => 'approved', 'name' => 'Home desktop']);
    ($this->page)(['code' => $code], ['state' => 'enter-error']);

    // The success page stays after the device collected its token.
    $authorization->refresh()->forceFill(['status' => 'redeemed', 'redeemed_at' => now()])->save();
    ($this->page)(['code' => $code, 'result' => 'approved'], ['state' => 'approved', 'name' => 'Home desktop']);
    $this->user = User::factory()->create();
    ($this->page)(['code' => $code, 'result' => 'approved'], ['state' => 'enter-error']);
});

it('turns a sign-in down without creating a device', function (): void {
    $code = ($this->start)()->user_code;

    $this->actingAs($this->user)->post(route('device.deny'), ['code' => $code])->assertRedirect(route('device.show', ['code' => $code, 'result' => 'denied']));

    expect(Device::query()->count())->toBe(0);
    ($this->page)(['code' => $code, 'result' => 'denied'], ['state' => 'denied']);
});

it('names the reported device in every state that shows it', function (string $kind, string $state): void {
    $authorization = ($this->start)(['name' => 'Test Mac', 'os' => '27.2', 'arch' => null, 'kind' => DeviceKind::from($kind), 'model' => 'Mac16,1', 'app_version' => '1.0.0']);
    $query = ['code' => $authorization->user_code];

    if ($state === 'expired') {
        $authorization->update(['expires_at' => now()->subSecond()]);
    }

    if ($state === 'denied') {
        app(DeviceFlow::class)->deny($authorization);
        $query['result'] = 'denied';
    }

    ($this->page)($query, ['state' => $state, 'kind' => $kind, 'model' => 'Mac16,1', 'app_version' => '1.0.0', 'os' => '27.2']);
})->with([['mac', 'confirm'], ['mac', 'expired'], ['mac', 'denied'], ['phone', 'confirm']]);

it('allows 10 code lookups a minute, over showing, approving and denying', function (): void {
    $this->actingAs($this->user);
    RateLimiter::increment('device-code-lookup:' . $this->user->id, 60, 9);

    $this->get(route('device.show', ['code' => 'ZZZZ-ZZZZ']))->assertOk();
    $this->get(route('device.show', ['code' => 'ZZZZ-ZZZZ']))->assertStatus(429);
    $this->post(route('device.approve'), ['code' => 'ZZZZ-ZZZZ'])->assertStatus(429);
    $this->post(route('device.deny'), ['code' => 'ZZZZ-ZZZZ'])->assertStatus(429);
});
