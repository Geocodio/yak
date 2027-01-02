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
    expect($vault->only('pending_token', 'token', 'vault_id', 'name', 'items_count'))->toBe(['pending_token' => null, 'token' => ONE_PASSWORD_TOKEN, 'vault_id' => 'vault1', 'name' => 'Vault 1', 'items_count' => 2])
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

it('keeps the working token until the new one works', function (string $answer, int $exitCode, string $why) {
    $vault = OnePasswordVault::factory()->create(['user_id' => $this->user->id]);
    Process::fake(['*vault*list*' => Process::result($answer, $exitCode === 0 ? '' : '[ERROR] invalid credentials provided', $exitCode)]);

    $this->post(route('settings.one-password.store'), ['token' => ONE_PASSWORD_TOKEN]);

    expect($vault->refresh()->only('token', 'pending_token', 'vault_id'))->toBe(['token' => 'ops_test-token', 'pending_token' => null, 'vault_id' => 'vault1'])
        ->and($vault->isUsable())->toBeTrue()
        ->and(ActionRun::query()->sole()->message)->toContain($why);
})->with([
    'refused' => ['', 8, 'refused Yak’s token'],
    'too many vaults' => ['[{"id":"a","name":"A"},{"id":"b","name":"B"}]', 0, 'reaches 2 vaults'],
]);

it('replaces a token that stopped working', function () {
    $vault = OnePasswordVault::factory()->create(['user_id' => $this->user->id, 'broken_at' => now()]);
    Process::fake(['*vault*list*' => Process::result('[{"id":"vault2","name":"New"}]'), '*item*list*' => Process::result('[]')]);

    $this->post(route('settings.one-password.store'), ['token' => ONE_PASSWORD_TOKEN]);

    expect($vault->refresh()->only('token', 'pending_token', 'name', 'broken_at'))->toBe(['token' => ONE_PASSWORD_TOKEN, 'pending_token' => null, 'name' => 'New', 'broken_at' => null]);
});

it('leaves a newer token alone when the check of the old one ends', function (string $answer, int $exitCode) {
    $vault = OnePasswordVault::factory()->create(['user_id' => $this->user->id, 'token' => null, 'pending_token' => 'ops_first', 'vault_id' => null]);
    $run = ActionRun::factory()->create(['subject_type' => $this->user->getMorphClass(), 'subject_id' => $this->user->id, 'kind' => CheckOnePasswordVaultJob::RUN_KIND, 'status' => 'pending']);
    Process::fake(['*' => function () use ($vault, $answer, $exitCode) {
        $vault->fresh()->update(['pending_token' => 'ops_second']);

        return Process::result($answer, $exitCode === 0 ? '' : 'invalid credentials', $exitCode);
    }]);

    app()->call([new CheckOnePasswordVaultJob($this->user->id, $run->id), 'handle']);

    expect($vault->fresh()?->only('token', 'pending_token'))->toBe(['token' => null, 'pending_token' => 'ops_second']);
})->with(['it works' => ['[{"id":"a","name":"A"}]', 0], 'it is refused' => ['', 8], 'it reaches too much' => ['[{"id":"a"},{"id":"b"}]', 0]]);

it('gives the tool a folder of its own that nobody else can read', function () {
    Process::fake(['*' => Process::result('[]')]);

    app(OnePassword::class)->items(OnePasswordVault::factory()->create());

    Process::assertRan(function ($process): bool {
        $home = $process->environment['HOME'];

        return $home === $process->environment['XDG_CONFIG_HOME'] && ! str_starts_with($home, storage_path()) && (fileperms($home) & 0777) === 0700;
    });
});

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

it('offers the fields that hold a key, the most likely first, then the plain ones, and never a one-time code or a note', function () {
    Process::fake(['*' => Process::result((string) json_encode(['fields' => [
        ['id' => 'username', 'type' => 'STRING', 'label' => 'username', 'value' => 'sam'],
        ['id' => 'notesPlain', 'type' => 'STRING', 'purpose' => 'NOTES', 'value' => 'old key: abc'],
        ['id' => 'x4', 'type' => 'STRING', 'label' => 'empty'],
        ['id' => 'x1', 'type' => 'CONCEALED', 'label' => 'recovery'],
        ['id' => 'x2', 'type' => 'CONCEALED', 'label' => 'API token'],
        ['id' => 'x3', 'type' => 'OTP', 'label' => 'one-time password'],
        ['id' => 'password', 'type' => 'CONCEALED', 'purpose' => 'PASSWORD', 'label' => 'password'],
    ]]))]);
    $vault = OnePasswordVault::factory()->create();

    expect(array_column(app(OnePassword::class)->fields($vault, 'a'), 'id'))->toBe(['password', 'x2', 'x1', 'username'])
        ->and(fn () => app(OnePassword::class)->read($vault, 'a', 'x3'))->toThrow(OnePasswordFailed::class);
});

it('picks the fields for the variables of common tools', function (array $labels, string $variable, array $also, bool $isHidden, ?string $key, array $picked) {
    $fields = array_map(fn (string $label): array => ['id' => ltrim($label, '*'), 'label' => ltrim($label, '*'), 'isSecret' => str_starts_with($label, '*')], $labels);

    $match = ItemMatch::fields($fields, $variable, $also, $isHidden);

    expect($match['fieldId'])->toBe($key)->and(array_column($match['also'], 'fieldId', 'variable'))->toBe($picked);
})->with([
    'AWS, both concealed' => [['*access key id', '*secret access key', 'region'], 'AWS_SECRET_ACCESS_KEY', ['AWS_ACCESS_KEY_ID', 'AWS_REGION'], false, 'secret access key', ['AWS_ACCESS_KEY_ID' => 'access key id', 'AWS_REGION' => 'region']],
    'Cloudflare' => [['*credential', 'zone id', 'Account ID'], 'CLOUDFLARE_API_TOKEN', ['CLOUDFLARE_ACCOUNT_ID'], true, 'credential', ['CLOUDFLARE_ACCOUNT_ID' => 'Account ID']],
    'MySQL' => [['*password', 'server', 'username', 'database'], 'MYSQL_PWD', ['MYSQL_HOST', 'MYSQL_USER', 'MYSQL_DB'], false, 'password', ['MYSQL_HOST' => 'server', 'MYSQL_USER' => 'username', 'MYSQL_DB' => 'database']],
    'a secret beside a hidden key' => [['*credential', '*account id'], 'CLOUDFLARE_API_TOKEN', ['CLOUDFLARE_ACCOUNT_ID'], true, 'credential', ['CLOUDFLARE_ACCOUNT_ID' => null]],
    'no key' => [['username'], 'THE_KEY', ['THE_USER'], true, null, ['THE_USER' => 'username']],
]);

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
