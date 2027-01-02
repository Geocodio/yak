<?php

use App\Jobs\Settings\RunSkillActionJob;
use App\Models\ActionRun;
use App\Models\User;
use App\Services\Remote\RemoteAudience;
use App\Services\Remote\RemoteRead;
use App\Services\SkillsCatalog;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;

/** The newest run; the sync queue has run its job in the request. */
function restLatestSkillRun(): ActionRun
{
    return ActionRun::query()->latest('id')->firstOrFail();
}

beforeEach(function () {
    config()->set('yak.plugins_dir', sys_get_temp_dir() . '/yak-no-plugins');
    config()->set('yak.skills_dir', sys_get_temp_dir() . '/yak-no-skills');
    $this->user = User::factory()->admin()->create();
});

it('runs the claude command for each change and says what happened', function (string $method, string $route, array $parameters, array $data, string $command, string $message, string $output = 'ok') {
    Process::fake(['*' => Process::result(output: $output)]);

    $this->actingAs($this->user)->{$method}(route($route, $parameters), $data)->assertRedirect();

    expect(restLatestSkillRun()->status)->toBe('done')
        ->and(restLatestSkillRun()->result['message'])->toBe($message)
        // What is installed changed, so the page's copy is read again at once.
        ->and(RemoteRead::read(SkillsCatalog::CACHE_KEY, 300, static fn (): array => [], RemoteAudience::forUser(1, ['catalog']))['state'])->toBe('ready');
    Process::assertRan(fn ($process) => str_contains($process->command, $command));
})->with([
    'install from a marketplace' => ['post', 'skills.install', [], ['name' => 'code-review', 'marketplace' => 'official'], "plugins install 'code-review@official'", 'Installed code-review.'],
    'install by name alone' => ['post', 'skills.install', [], ['name' => 'code-review', 'marketplace' => ''], "plugins install 'code-review'", 'Installed code-review.'],
    'install from a url' => ['post', 'skills.install', [], ['url' => 'https://github.com/owner/plugin.git'], "plugins install 'https://github.com/owner/plugin.git'", 'Plugin installed.'],
    'enable' => ['patch', 'skills.update', ['code-review@official'], ['enabled' => true], "plugins enable 'code-review@official'", 'Enabled code-review@official.'],
    'disable' => ['patch', 'skills.update', ['code-review@official'], ['enabled' => false], "plugins disable 'code-review@official'", 'Disabled code-review@official.'],
    'uninstall' => ['delete', 'skills.destroy', ['code-review@official'], [], "plugins uninstall 'code-review@official'", 'Uninstalled code-review@official.'],
    'update to a new version' => ['post', 'skills.upgrade', ['code-review@official'], [], "plugins update 'code-review@official' --yes", 'Updated code-review@official (2.1.0).', "✔ Updated code-review to version (2.1.0).\n"],
    'already the latest' => ['post', 'skills.upgrade', ['code-review@official'], [], 'plugins update', 'code-review@official is already at the latest version (0120fb83da5d).', "✔ code-review is already at the latest version (0120fb83da5d).\n"],
    'add a marketplace' => ['post', 'marketplaces.store', [], ['source' => 'github:acme/plugins'], "plugins marketplace add 'github:acme/plugins'", 'Marketplace added.'],
    'remove a marketplace' => ['delete', 'marketplaces.destroy', ['acme-plugins'], [], "plugins marketplace remove 'acme-plugins'", 'Removed marketplace acme-plugins.'],
    'refresh marketplaces' => ['post', 'marketplaces.refresh', [], [], 'plugins marketplace update', 'Marketplaces refreshed.'],
]);

it('shows the command line error as it is', function (string $route, array $data, string $message) {
    Process::fake(['*' => Process::result(errorOutput: 'boom', exitCode: 1)]);

    $this->actingAs($this->user)->post(route($route), $data)->assertRedirect();

    expect(restLatestSkillRun()->status)->toBe('failed')->and(restLatestSkillRun()->message)->toBe($message);
})->with([
    ['skills.install', ['name' => 'code-review', 'marketplace' => 'official'], "claude plugins install 'code-review@official' failed: boom"],
    ['marketplaces.store', ['source' => 'github:acme/plugins'], "claude plugins marketplace add 'github:acme/plugins' failed: boom"],
]);

it('validates what a person sends', function () {
    Queue::fake();
    $this->actingAs($this->user);

    $this->post(route('skills.install'), [])->assertSessionHasErrors(['url', 'name']);
    $this->patch(route('skills.update', 'a@b'), [])->assertSessionHasErrors(['enabled']);
    $this->post(route('marketplaces.store'), ['source' => 'ab'])->assertSessionHasErrors(['source']);

    Queue::assertNothingPushed();
});

it('makes no command line call in the request and queues one job for each change', function () {
    Process::fake();
    Queue::fake();
    $this->actingAs($this->user);

    $this->post(route('skills.install'), ['name' => 'code-review', 'marketplace' => 'official'])->assertRedirect();
    $this->patch(route('skills.update', 'code-review@official'), ['enabled' => true])->assertRedirect();
    $this->post(route('skills.upgrade', 'code-review@official'))->assertRedirect();
    $this->post(route('marketplaces.refresh'))->assertRedirect();
    $this->post(route('marketplaces.store'), ['source' => 'github:acme/plugins'])->assertRedirect();
    $this->delete(route('marketplaces.destroy', 'acme-plugins'))->assertRedirect();
    $this->delete(route('skills.destroy', 'other@official'))->assertRedirect();
    $this->delete(route('mcp.destroy', 'old-server'))->assertRedirect();

    Process::assertNothingRan();
    Queue::assertPushed(RunSkillActionJob::class, 8);
    expect(ActionRun::query()->where('status', 'pending')->count())->toBe(8);
});

it('joins a second install click to the run already pending', function () {
    Queue::fake();
    $this->actingAs($this->user);

    $this->post(route('skills.install'), ['name' => 'code-review', 'marketplace' => 'official']);
    $this->post(route('skills.install'), ['name' => 'code-review', 'marketplace' => 'official']);

    expect(ActionRun::query()->where('kind', 'skills.install:code-review@official')->count())->toBe(1);
    Queue::assertPushed(RunSkillActionJob::class, 1);
});

it('cancels a running install when the plugin is removed, and removes it quietly', function () {
    Queue::fake();
    $this->actingAs($this->user);

    $this->post(route('skills.install'), ['name' => 'code-review', 'marketplace' => 'official']);
    $this->delete(route('skills.destroy', 'code-review@official'))->assertRedirect();

    $install = ActionRun::query()->where('kind', 'skills.install:code-review@official')->sole();
    expect($install->status)->toBe('failed')->and($install->message)->toBe('Cancelled');
    Queue::assertPushed(RunSkillActionJob::class, fn (RunSkillActionJob $job) => $job->action === 'uninstall' && $job->isQuiet);
});

it('does not run a cancelled install or let it report done', function () {
    Process::fake();
    $run = ActionRun::factory()->create(['kind' => 'skills.install:code-review@official', 'status' => 'failed', 'message' => 'Cancelled']);

    RunSkillActionJob::dispatchSync('install', ['name' => 'code-review', 'marketplace' => 'official'], $run->id);

    Process::assertNothingRan();
    expect($run->fresh()->status)->toBe('failed')->and($run->fresh()->message)->toBe('Cancelled');
});

it('lets nobody who is signed out see or change skills', function () {
    Queue::fake();
    $requests = [
        ['get', route('skills')],
        ['post', route('skills.install')],
        ['patch', route('skills.update', 'a@b')],
        ['post', route('skills.upgrade', 'a@b')],
        ['delete', route('skills.destroy', 'a@b')],
        ['post', route('marketplaces.store')],
        ['post', route('marketplaces.refresh')],
        ['delete', route('marketplaces.destroy', 'acme')],
    ];

    foreach ($requests as [$method, $url]) {
        $this->{$method}($url, ['name' => 'code-review', 'enabled' => true, 'source' => 'github:acme/plugins'])->assertRedirect(route('login'));
    }

    Queue::assertNothingPushed();
});

it('lets a member look at the skills and change nothing', function (string $method, string $route, array $parameters = []) {
    Queue::fake();
    $this->actingAs(User::factory()->create());

    $this->{$method}(route($route, $parameters), ['name' => 'code-review', 'enabled' => true, 'source' => 'github:acme/plugins'])->assertForbidden();

    expect(ActionRun::query()->count())->toBe(0);
    Queue::assertNothingPushed();
    $this->get(route('skills'))->assertOk();
})->with([
    'install' => ['post', 'skills.install'],
    'enable or disable' => ['patch', 'skills.update', ['a@b']],
    'update' => ['post', 'skills.upgrade', ['a@b']],
    'uninstall' => ['delete', 'skills.destroy', ['a@b']],
    'add a marketplace' => ['post', 'marketplaces.store'],
    'refresh the marketplaces' => ['post', 'marketplaces.refresh'],
    'remove a marketplace' => ['delete', 'marketplaces.destroy', ['acme']],
]);
