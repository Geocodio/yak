<?php

use App\Jobs\Settings\CheckOnePasswordVaultJob;
use App\Models\ActionRun;
use App\Models\OnePasswordVault;
use App\Models\User;
use App\Services\OnePassword\ItemMatch;
use App\Services\OnePassword\OnePassword;
use App\Services\OnePassword\OnePasswordFailed;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;

const ONE_PASSWORD_TOKEN = 'ops_eyJzaWduSW5BZGRyZXNzIjoibXkuMXBhc3N3b3JkLmNvbSJ9';

beforeEach(function () {
    Process::preventStrayProcesses();
    $this->user = User::factory()->create();
    $this->actingAs($this->user);
    $this->vaults = fn (int $count): string => (string) json_encode(array_map(fn (int $number): array => ['id' => "vault{$number}", 'name' => "Vault {$number}"], $count === 0 ? [] : range(1, $count)));
});

it('connects a token for one vault', function () {
    Process::fake(['*vault*list*' => Process::result(($this->vaults)(1)), '*item*list*' => Process::result('[{"id":"a","title":"A"},{"id":"b","title":"B"}]')]);

    $this->post(route('settings.one-password.store'), ['token' => ' ' . ONE_PASSWORD_TOKEN . "\n"])->assertSessionHasNoErrors();

    $vault = OnePasswordVault::query()->sole();
    expect($vault->only('token', 'vault_id', 'name', 'items_count'))->toBe(['token' => ONE_PASSWORD_TOKEN, 'vault_id' => 'vault1', 'name' => 'Vault 1', 'items_count' => 2])
        ->and((string) DB::table('one_password_vaults')->value('token'))->not->toContain('ops_');
    $this->get(route('settings.one-password'))->assertInertia(fn (AssertableInertia $page) => $page->component('Settings/OnePassword')->where('vault.name', 'Vault 1')->where('vault.isBroken', false)->missing('vault.token'));
});

it('throws a token away that reaches another number of vaults than one', function (int $count, string $why) {
    Process::fake(['*' => Process::result(($this->vaults)($count))]);

    $this->post(route('settings.one-password.store'), ['token' => ONE_PASSWORD_TOKEN]);

    expect(OnePasswordVault::query()->count())->toBe(0)
        ->and(ActionRun::query()->sole()->only('status'))->toBe(['status' => 'failed'])
        ->and(ActionRun::query()->sole()->message)->toContain($why);
})->with([[0, 'reaches no vault'], [3, 'reaches 3 vaults']]);

it('refuses text that is not a service account token, and asks 1Password nothing', function () {
    Queue::fake();

    $this->post(route('settings.one-password.store'), ['token' => 'my password'])->assertSessionHasErrors('token');

    expect(session()->getOldInput('token'))->toBeNull();
    Queue::assertNothingPushed();
});

it('marks a token that stopped working and keeps one after an outage', function (string $error, int $exitCode, bool $isBroken, string $why) {
    $vault = OnePasswordVault::factory()->create(['user_id' => $this->user->id]);
    Process::fake(['*' => Process::result(errorOutput: $error, exitCode: $exitCode)]);

    $this->post(route('settings.one-password.check'));

    expect($vault->refresh()->broken_at !== null)->toBe($isBroken)
        ->and(ActionRun::query()->where('kind', CheckOnePasswordVaultJob::RUN_KIND)->sole()->message)->toContain($why);
})->with([
    'refused' => ['[ERROR] failed to DecodeSACredentials: invalid credentials provided', 8, true, 'refused Yak’s token'],
    'no network' => ['[ERROR] dial tcp: lookup my.1password.com: no such host', 1, false, 'did not answer'],
    'limit' => ['[ERROR] Too many requests. rate limit exceeded', 1, false, 'hourly limit'],
    'no tool' => ['sh: op: not found', 127, false, 'command line tool'],
]);

it('removes only the token of the person', function () {
    OnePasswordVault::factory()->create(['user_id' => $this->user->id]);
    $other = OnePasswordVault::factory()->create();

    $this->delete(route('settings.one-password.destroy'))->assertRedirect();

    expect(OnePasswordVault::query()->pluck('id')->all())->toBe([$other->id]);
});

it('offers the fields that hold a key, the most likely first, and never a one-time code', function () {
    Process::fake(['*' => Process::result((string) json_encode(['fields' => [
        ['id' => 'username', 'type' => 'STRING', 'label' => 'username'],
        ['id' => 'x1', 'type' => 'CONCEALED', 'label' => 'recovery'],
        ['id' => 'x2', 'type' => 'CONCEALED', 'label' => 'API token'],
        ['id' => 'x3', 'type' => 'OTP', 'label' => 'one-time password'],
        ['id' => 'password', 'type' => 'CONCEALED', 'purpose' => 'PASSWORD', 'label' => 'password'],
    ]]))]);
    $vault = OnePasswordVault::factory()->create();

    expect(array_column(app(OnePassword::class)->fields($vault, 'a'), 'id'))->toBe(['password', 'x2', 'x1'])
        ->and(fn () => app(OnePassword::class)->read($vault, 'a', 'x3'))->toThrow(OnePasswordFailed::class);
});

it('picks the item that the request means, or none', function (string $label, array $hosts, ?string $picked) {
    $items = [
        ['id' => 'stripe', 'title' => 'Stripe API key', 'category' => '', 'hosts' => []],
        ['id' => 'mail', 'title' => 'Mail server', 'category' => '', 'hosts' => ['account.postmarkapp.com']],
        ['id' => 'live', 'title' => 'Sendgrid live', 'category' => '', 'hosts' => []],
        ['id' => 'test', 'title' => 'Sendgrid test', 'category' => '', 'hosts' => []],
    ];

    expect(ItemMatch::best($items, $label, 'THE_KEY', $hosts)['id'] ?? null)->toBe($picked);
})->with([
    'by title' => ['Stripe key', [], 'stripe'],
    'by website' => ['Postmark key', ['api.postmarkapp.com'], 'mail'],
    'by the better title' => ['Sendgrid test key', [], 'test'],
    'only common words' => ['API key', [], null],
]);
