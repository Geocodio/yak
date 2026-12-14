<?php

use App\Models\User;
use App\Services\Settings\EditableSettings;
use Illuminate\Support\Facades\Process;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function (): void {
    $this->commit = '90256cee9aa11bb22cc33dd44ee55ff667788990';
    config(['yak.version.commit' => $this->commit, 'yak.version.deployed_at' => '2026-12-14T12:00:00Z']);
});

it('shares the running commit and the time of the deploy with a signed-in person', function (): void {
    $this->actingAs(User::factory()->create())->get(route('profile.edit'))
        ->assertInertia(fn (Assert $page) => $page->where('version', [
            'commit' => '90256cee',
            'url' => "https://github.com/Geocodio/yak/commit/{$this->commit}",
            'deployedAt' => '2026-12-14T12:00:00Z',
        ]));
});

it('shares no version outside a built image', function (): void {
    config(['yak.version.commit' => null]);

    $this->actingAs(User::factory()->create())->get(route('profile.edit'))
        ->assertInertia(fn (Assert $page) => $page->where('version', null));
});

it('hides the version for everyone when an admin turns it off', function (): void {
    app(EditableSettings::class)->refresh();

    $this->actingAs(User::factory()->admin()->create())
        ->put(route('settings.limits.update'), ['values' => ['show_version' => false]])
        ->assertSessionHasNoErrors();

    $this->actingAs(User::factory()->create())->get(route('profile.edit'))
        ->assertInertia(fn (Assert $page) => $page->where('version', null));
});

it('keeps the time of the deploy when the container restarts', function (): void {
    preg_match('/^\[ -s .*yak-deployed-at$/m', (string) file_get_contents(base_path('docker/entrypoint.sh')), $matches);
    $file = tempnam(sys_get_temp_dir(), 'deployed-at');
    $command = str_replace('/etc/yak-deployed-at', $file, $matches[0]);

    try {
        Process::run(['bash', '-c', $command])->throw();
        expect(file_get_contents($file))->toMatch('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/');

        file_put_contents($file, '2026-12-01T00:00:00Z');
        Process::run(['bash', '-c', $command])->throw();
        expect(file_get_contents($file))->toBe('2026-12-01T00:00:00Z');
    } finally {
        unlink($file);
    }
});
