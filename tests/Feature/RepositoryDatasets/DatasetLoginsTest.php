<?php

use App\DataTransferObjects\DatasetUnitState;
use App\Enums\DatasetUpdateStatus;
use App\Models\DatasetLogin;
use App\Models\Repository;
use App\Models\RepositoryConfigFile;
use App\Models\User;
use App\Services\Datasets\DatasetConfig;
use App\Services\Datasets\DatasetSecrets;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;

require_once __DIR__ . '/DataUpdateWorld.php';

beforeEach(function (): void {
    dataUpdateWorld();
    $this->admin = User::factory()->admin()->create(['name' => 'Jane Cooper']);
    $this->actingAs($this->admin);
});

afterEach(fn () => dataUpdateForgetLogins());

it('encrypts a saved login and shows it to nobody again', function (): void {
    $this->post(route('settings.dataset-logins.store'), ['name' => 'DATA_TOKEN', 'secret' => 'tok-secret-77'])
        ->assertRedirect(route('settings.dataset-logins'))->assertSessionHas('success', 'DATA_TOKEN saved.');

    $login = DatasetLogin::sole();
    expect($login->value)->toBe('tok-secret-77')
        ->and($login->updated_by_user_id)->toBe($this->admin->id)
        ->and(DB::table('dataset_logins')->value('value'))->not->toContain('tok-secret-77')
        ->and($login->toJson())->not->toContain('value');
    $this->get(route('settings.dataset-logins'))->assertDontSee('tok-secret-77');

    $this->patch(route('settings.dataset-logins.update', $login), ['name' => 'OTHER', 'secret' => 'new-one'])->assertRedirect();
    expect($login->fresh()->only(['name', 'value']))->toBe(['name' => 'DATA_TOKEN', 'value' => 'new-one']);

    $this->delete(route('settings.dataset-logins.destroy', $login))->assertRedirect();
    expect(DatasetLogin::count())->toBe(0);
});

it('turns a member away', function (): void {
    $login = DatasetLogin::factory()->create(['value' => 'kept']);
    $this->actingAs(User::factory()->create(['is_admin' => false]));

    $this->get(route('settings.dataset-logins'))->assertForbidden();
    $this->post(route('settings.dataset-logins.store'), ['name' => 'NEW', 'secret' => 'x'])->assertForbidden();
    $this->patch(route('settings.dataset-logins.update', $login), ['secret' => 'x'])->assertForbidden();
    $this->delete(route('settings.dataset-logins.destroy', $login))->assertForbidden();

    expect(DatasetLogin::sole()->value)->toBe('kept');
});

it('refuses a bad name or value and keeps the value out of the session', function (array $input, string $field): void {
    DatasetLogin::factory()->create(['name' => 'TAKEN']);

    $this->post(route('settings.dataset-logins.store'), $input)->assertSessionHasErrors([$field]);

    expect(DatasetLogin::count())->toBe(1)
        ->and(json_encode(session()->all()))->not->toContain('tok-secret');
})->with([
    'a name that exists' => [['name' => 'TAKEN', 'secret' => 'tok-secret'], 'name'],
    'small letters' => [['name' => 'data_token', 'secret' => 'tok-secret'], 'name'],
    'a setting of Yak' => [['name' => 'YAK_KEY', 'secret' => 'tok-secret'], 'name'],
    'a variable of the shell' => [['name' => 'PATH', 'secret' => 'tok-secret'], 'name'],
    'no value' => [['name' => 'NEW', 'secret' => ''], 'secret'],
    'two lines' => [['name' => 'NEW', 'secret' => "tok-secret\nb"], 'secret'],
    'a list' => [['name' => ['NEW'], 'secret' => 'tok-secret'], 'name'],
]);

it('moves a value from the server into Yak without asking for it', function (): void {
    $this->post(route('settings.dataset-logins.store'), ['name' => 'STORE_PASSWORD'])->assertSessionHasNoErrors();

    expect(DatasetLogin::sole()->value)->toBe('store-pass-9');
});

it('uses the saved login before the one on the server, and never another name', function (): void {
    DatasetLogin::factory()->create(['name' => 'STORE_PASSWORD', 'value' => 'saved-pass']);
    DatasetLogin::factory()->create(['name' => 'OTHER', 'value' => 'not-asked']);
    $secrets = fn (): DatasetSecrets => DatasetSecrets::for(DatasetConfig::fromStorage($this->repository));

    expect($secrets()->environment())->toBe(['STORE_USERNAME' => 'store-user', 'STORE_PASSWORD' => 'saved-pass']);

    // A value that the app key no longer opens never falls back to the server's.
    DB::table('dataset_logins')->where('name', 'STORE_PASSWORD')->update(['value' => 'garbage']);
    expect($secrets()->missing())->toBe(['STORE_PASSWORD']);
});

it('shows a login that the app key no longer opens as missing, and replaces it', function (): void {
    $login = DatasetLogin::factory()->create(['name' => 'STORE_PASSWORD']);
    DB::table('dataset_logins')->update(['value' => (new Encrypter(random_bytes(32), 'AES-256-CBC'))->encryptString('old')]);

    $this->get(route('settings.dataset-logins'))->assertInertia(fn (AssertableInertia $page) => $page
        ->where('logins.0.id', $login->id)->where('logins.0.name', 'STORE_PASSWORD')->where('logins.0.state', 'missing'));
    $this->patch(route('settings.dataset-logins.update', $login), ['secret' => 'new-one'])->assertRedirect(route('settings.dataset-logins'));

    expect($login->fresh()->value)->toBe('new-one');
});

it('lists what is missing first, then the server, then saved logins, with who asks', function (): void {
    DatasetLogin::factory()->create(['name' => 'STORE_PASSWORD', 'updated_by_user_id' => $this->admin->id]);
    $ask = fn (Repository $repository, array $names) => RepositoryConfigFile::create(['repository_id' => $repository->id, 'name' => 'config.yml', 'content' => '', 'data' => ['data' => ['secrets' => $names]]]);
    $ask($this->repository, ['STORE_PASSWORD', 'MIRROR_KEY']);
    RepositoryConfigFile::create(['repository_id' => Repository::factory()->create()->id, 'name' => 'config.yml', 'content' => '', 'data' => null]);

    $this->get(route('settings.dataset-logins', ['login' => 'MIRROR_KEY']))->assertInertia(fn (AssertableInertia $page) => $page
        ->component('Settings/DatasetLogins')
        ->where('opened', 'MIRROR_KEY')
        ->where('logins.0', ['id' => null, 'name' => 'MIRROR_KEY', 'state' => 'missing', 'askedBy' => [['id' => $this->repository->id, 'slug' => 'acme-app']], 'hiddenAskers' => 0, 'changedAt' => null, 'changedBy' => null, 'isOnServer' => false])
        ->where('logins.1.name', 'STORE_USERNAME')->where('logins.1.state', 'server')->where('logins.1.askedBy', [])
        ->where('logins.2.name', 'STORE_PASSWORD')->where('logins.2.state', 'saved')->where('logins.2.changedBy', 'Jane Cooper')->where('logins.2.isOnServer', true)
        ->has('logins', 3));
});

it('counts a repository that the admin cannot open, without its name', function (): void {
    askGitHubWhoOpensRepositories();
    RepositoryConfigFile::create(['repository_id' => $this->repository->id, 'name' => 'config.yml', 'content' => '', 'data' => ['data' => ['secrets' => ['MIRROR_KEY']]]]);

    $this->get(route('settings.dataset-logins'))->assertDontSee('acme-app')
        ->assertInertia(fn (AssertableInertia $page) => $page->where('logins.0.askedBy', [])->where('logins.0.hiddenAskers', 1));
});

it('redacts the value that a running update started with after somebody replaced it', function (): void {
    $login = DatasetLogin::factory()->create(['name' => 'STORE_PASSWORD', 'value' => 'first-pass']);
    $update = dataUpdateAdvance()->updates()->sole();

    expect($this->sandbox->startedWith)->toBe(['STORE_USERNAME' => 'store-user', 'STORE_PASSWORD' => 'first-pass'])
        ->and(DB::table('dataset_updates')->value('login_values'))->not->toBeNull()->not->toContain('first-pass');

    $login->update(['value' => 'second-pass']);
    $this->sandbox->tail = 'signed in with first-pass and second-pass';
    dataUpdateAdvance();
    expect($update->fresh()->output_tail)->toBe('signed in with [redacted] and [redacted]');

    $login->delete();
    dataUpdateForgetLogins();
    $this->sandbox->unit = DatasetUnitState::Failed;
    dataUpdateAdvance();
    expect($update->fresh()->output_tail)->toBe('signed in with [redacted] and second-pass')
        ->and($update->fresh()->status)->toBe(DatasetUpdateStatus::Failed)
        ->and($update->fresh()->login_values)->toBeNull();
});

it('ends a running update as failed, without its output, after the app key changed', function (): void {
    $update = dataUpdateAdvance()->updates()->sole();
    DB::table('dataset_updates')->update(['login_values' => (new Encrypter(random_bytes(32), 'AES-256-CBC'))->encryptString('[]')]);
    $this->sandbox->tail = 'signed in with store-pass-9';

    $dataset = dataUpdateAdvance();

    expect($update->fresh()->only(['status', 'error', 'output_tail', 'login_values', 'sandbox_name']))
        ->toBe(['status' => DatasetUpdateStatus::Failed, 'error' => 'The app key changed during the download.', 'output_tail' => null, 'login_values' => null, 'sandbox_name' => null])
        ->and($dataset->failed_attempts)->toBe(1);
});

it('forgets the values of an update that ended well', function (): void {
    dataUpdateAdvance();
    $this->sandbox->unit = DatasetUnitState::Succeeded;
    dataUpdateAdvance();

    expect($this->dataset->updates()->sole()->status)->toBe(DatasetUpdateStatus::Changed)
        ->and($this->dataset->updates()->sole()->login_values)->toBeNull();
});

it('starts no command when a login was removed while the sandbox was made', function (): void {
    $this->sandbox->afterCreate = fn () => dataUpdateForgetLogins();

    $update = dataUpdateAdvance()->updates()->sole();

    expect($this->sandbox->count('start'))->toBe(0)
        ->and($update->error)->toBe('This server has no value for STORE_USERNAME, STORE_PASSWORD.')
        ->and($this->dataset->fresh()->failed_attempts)->toBe(0);
});
