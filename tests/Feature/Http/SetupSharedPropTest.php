<?php

use App\Http\Middleware\HandleInertiaRequests;
use App\Models\ClaudeAccount;
use App\Models\Device;
use App\Models\User;
use App\Services\ClaudeAccounts\ClaudeModelCatalog;
use Illuminate\Http\Request;

function sharedSetupOf(User $user): array
{
    test()->actingAs($user);

    return test()->get(route('settings.claude-accounts'))->viewData('page')['props']['setup'];
}

beforeEach(function () {
    config(['app.url' => 'https://yak.example.com/', 'claude-accounts.admin_user_ids' => []]);
});

it('reports a new member as having nothing set up', function () {
    ClaudeAccount::factory()->create();

    expect(sharedSetupOf(User::factory()->create()))->toBe([
        'hasOwnAccount' => false,
        'brokenAccount' => null,
        'hasDevice' => false,
        'latestDeviceName' => null,
        'needsYakAccount' => false,
        'hasLinkedGitHub' => false,
        'opensPullRequestsAsYou' => false,
        'installCommand' => 'curl -fsSL https://yak.example.com/install | sh',
        'loginCommand' => 'yak login --url https://yak.example.com',
        'manualInstallCommands' => ['claude plugin marketplace add Geocodio/yak', 'claude plugin install yak@yak'],
        'models' => app(ClaudeModelCatalog::class)->families(),
        'appName' => config('app.name'),
    ]);
});

it('names the first broken own account and not one that is still checked', function () {
    $user = User::factory()->create();
    ClaudeAccount::factory()->for($user, 'owner')->create(['name' => 'Fine']);
    ClaudeAccount::factory()->for($user, 'owner')->create(['name' => 'Aardvark', 'status' => 'checking']);

    expect(sharedSetupOf($user))->toMatchArray(['hasOwnAccount' => true, 'brokenAccount' => null]);

    ClaudeAccount::factory()->for($user, 'owner')->invalid()->create(['name' => 'Zeta']);
    $alpha = ClaudeAccount::factory()->for($user, 'owner')->expired()->create(['name' => 'Alpha']);

    expect(sharedSetupOf($user)['brokenAccount'])->toBe(['id' => $alpha->id, 'name' => 'Alpha']);
});

it('reports the latest active device of the person and ignores revoked ones', function () {
    $user = User::factory()->create();
    Device::factory()->for($user)->revoked()->create(['name' => 'gone', 'created_at' => now()->addDay()]);
    Device::factory()->create(['name' => 'theirs', 'created_at' => now()->addDay()]);

    expect(sharedSetupOf($user))->toMatchArray(['hasDevice' => false, 'latestDeviceName' => null]);

    Device::factory()->for($user)->create(['name' => 'old', 'created_at' => now()->subDay()]);
    Device::factory()->for($user)->create(['name' => 'newest']);

    expect(sharedSetupOf($user))->toMatchArray(['hasDevice' => true, 'latestDeviceName' => 'newest']);
});

it('asks an admin for a shared account until a usable default exists', function () {
    $admin = User::factory()->admin()->create();
    expect(sharedSetupOf($admin)['needsYakAccount'])->toBeTrue();

    $account = ClaudeAccount::factory()->system()->default()->invalid()->create();
    expect(sharedSetupOf($admin)['needsYakAccount'])->toBeTrue();

    $account->update(['status' => 'active']);
    expect(sharedSetupOf($admin)['needsYakAccount'])->toBeFalse();
});

it('tells a linked person without a stored token apart and never sends the token', function () {
    $linked = User::factory()->withGitHub()->create();

    expect(sharedSetupOf($linked))->toMatchArray(['hasLinkedGitHub' => true, 'opensPullRequestsAsYou' => false]);

    $linked->forceFill(['github_access_token' => 'ghu_secret'])->save();
    $setup = sharedSetupOf($linked);

    expect($setup)->toMatchArray(['hasLinkedGitHub' => true, 'opensPullRequestsAsYou' => true])
        ->and(json_encode($setup))->not->toContain('ghu_secret');
});

it('shares null with a guest', function () {
    $shared = (new HandleInertiaRequests)->share(Request::create('/'));

    expect(value($shared['setup']))->toBeNull();
});
