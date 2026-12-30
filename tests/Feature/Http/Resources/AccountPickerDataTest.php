<?php

use App\Enums\ClaudeAccountKind;
use App\Http\Resources\AccountPickerData;
use App\Models\ClaudeAccount;
use App\Models\ClaudeAccountUsageSample;
use App\Models\Repository;
use App\Models\User;
use App\Models\UserRepositorySetting;
use App\Services\ClaudeAccounts\ClaudeModelCatalog;
use Database\Factories\ClaudeAccountUsageSampleFactory;
use Illuminate\Support\Facades\DB;

function checkedPickerAccount(ClaudeAccount $account): ClaudeAccount
{
    $account->forceFill(['validated_at' => now()])->save();

    return $account;
}

it('lists the own and the shared accounts by name, never those of another person, and only shared ones for a guest', function () {
    $me = User::factory()->create();
    $mine = checkedPickerAccount(ClaudeAccount::factory()->for($me, 'owner')->create(['name' => 'B mine']));
    $system = checkedPickerAccount(ClaudeAccount::factory()->system()->create(['name' => 'A yak']));
    checkedPickerAccount(ClaudeAccount::factory()->create(['name' => 'theirs']));

    $data = AccountPickerData::forUser($me);

    expect(array_column($data['accounts'], 'id'))->toBe([$system->id, $mine->id])
        ->and($data['accounts'][0])->toBe([
            'id' => $system->id, 'name' => 'A yak', 'kind' => 'setup_token', 'icon' => 'briefcase', 'color' => 'violet',
            'isSystem' => true, 'isDefault' => false, 'defaultModel' => 'sonnet', 'defaultEffort' => null, 'usable' => true, 'status' => 'active', 'fiveHour' => null, 'weekly' => null,
        ])
        ->and($data['models'])->toBe(app(ClaudeModelCatalog::class)->families())
        ->and(json_encode($data))->not->toContain('sk-ant-')
        ->and(array_column(AccountPickerData::forUser(null)['accounts'], 'id'))->toBe([$system->id]);
});

it('gives each account the latest reading of the limits it has', function () {
    $this->travelTo('2026-03-02 12:00:00');
    $me = User::factory()->create();
    [$both, $weeklyOnly, $reset, $unread, $apiKey] = array_map(
        fn (string $name): ClaudeAccount => checkedPickerAccount(ClaudeAccount::factory()->for($me, 'owner')->create(['name' => $name])),
        ['A both', 'B weekly only', 'C reset', 'D unread', 'E key'],
    );
    $apiKey->update(['kind' => ClaudeAccountKind::ApiKey]);
    $reading = fn (ClaudeAccount $account): ClaudeAccountUsageSampleFactory => ClaudeAccountUsageSample::factory()->for($account);
    $reading($both)->at(now()->subHour())->create(['utilisation' => 0.9]);
    $reading($both)->create(['utilisation' => 0.64]);
    $reading($both)->fiveHour()->create(['utilisation' => 0.82, 'resets_at' => now()->addHours(2)]);
    $reading($weeklyOnly)->create(['utilisation' => 0.41]);
    // A 5-hour limit the account no longer has.
    $reading($weeklyOnly)->fiveHour()->at(now()->subDays(8))->create(['utilisation' => 0.3]);
    $reading($reset)->at(now()->subDay())->create(['utilisation' => 1.0, 'resets_at' => now()->subHour()]);
    $reading($apiKey)->create();

    $accounts = collect(AccountPickerData::forUser($me)['accounts'])->keyBy('id');
    $percents = fn (ClaudeAccount $account): array => [$accounts[$account->id]['fiveHour']['percent'] ?? null, $accounts[$account->id]['weekly']['percent'] ?? null];

    expect($percents($both))->toBe([82, 64])
        ->and($accounts[$both->id]['fiveHour']['resetsAt'])->toBe(now()->addHours(2)->toIso8601String())
        ->and($percents($weeklyOnly))->toBe([null, 41])
        ->and($percents($reset))->toBe([null, 0])
        ->and($percents($unread))->toBe([null, null])
        ->and($percents($apiKey))->toBe([null, null]);
});

it('excludes unchecked throwaway rows and flags unusable accounts', function () {
    $me = User::factory()->create();
    ClaudeAccount::factory()->system()->create(['name' => 'validation-abc']);
    $expired = checkedPickerAccount(ClaudeAccount::factory()->for($me, 'owner')->expired()->create());

    $accounts = AccountPickerData::forUser($me)['accounts'];

    expect($accounts)->toHaveCount(1)->and($accounts[0]['id'])->toBe($expired->id)->and($accounts[0]['usable'])->toBeFalse();
});

it('reports the default account per active repository', function () {
    $me = User::factory()->create();
    $mine = checkedPickerAccount(ClaudeAccount::factory()->for($me, 'owner')->default()->create(['default_model' => 'haiku']));
    $repository = Repository::factory()->create(['is_active' => true]);

    expect(AccountPickerData::forUser($me)['defaultsByRepo'][$repository->slug])->toBe(['accountId' => $mine->id, 'brokenDefaultAccountId' => null, 'model' => 'haiku', 'effort' => null]);
});

it('reports brokenDefaultAccountId when the repository default is unusable', function () {
    $me = User::factory()->create();
    $repository = Repository::factory()->create(['is_active' => true]);
    $expired = checkedPickerAccount(ClaudeAccount::factory()->for($me, 'owner')->expired()->create());
    $valid = checkedPickerAccount(ClaudeAccount::factory()->for($me, 'owner')->default()->create());
    UserRepositorySetting::query()->create(['user_id' => $me->id, 'repo' => $repository->slug, 'claude_account_id' => $expired->id]);

    expect(AccountPickerData::forUser($me)['defaultsByRepo'][$repository->slug])
        ->toMatchArray(['accountId' => $valid->id, 'brokenDefaultAccountId' => $expired->id]);

    $valid->update(['is_default' => false]);
    expect(AccountPickerData::forUser($me)['defaultsByRepo'][$repository->slug]['brokenDefaultAccountId'])->toBe($expired->id);

    UserRepositorySetting::query()->update(['claude_account_id' => $valid->id]);
    expect(AccountPickerData::forUser($me)['defaultsByRepo'][$repository->slug]['brokenDefaultAccountId'])->toBeNull();
});

it('runs the same number of queries for many repositories as for one', function () {
    $me = User::factory()->create();
    $mine = checkedPickerAccount(ClaudeAccount::factory()->for($me, 'owner')->create());
    checkedPickerAccount(ClaudeAccount::factory()->system()->create());
    $addRepository = function () use ($me, $mine): void {
        $repository = Repository::factory()->create(['is_active' => true]);
        UserRepositorySetting::query()->create(['user_id' => $me->id, 'repo' => $repository->slug, 'claude_account_id' => $mine->id]);
    };
    $countQueries = function () use ($me): int {
        DB::enableQueryLog();
        DB::flushQueryLog();
        AccountPickerData::forUser($me);

        return count(DB::getQueryLog());
    };

    $addRepository();
    $countQueries();
    $forOne = $countQueries();
    foreach (range(1, 5) as $_) {
        $addRepository();
    }

    expect($countQueries())->toBe($forOne);
});

it('runs the same number of queries for many repositories while the fallback account covers the shared one', function () {
    $me = User::factory()->create();
    $backup = checkedPickerAccount(ClaudeAccount::factory()->system()->create(['is_fallback' => true]));
    checkedPickerAccount(ClaudeAccount::factory()->system()->default()->create(['covered_by_account_id' => $backup->id, 'covered_until' => now()->addDay()]));
    $countQueries = function () use ($me, $backup): int {
        DB::enableQueryLog();
        DB::flushQueryLog();
        expect(collect(AccountPickerData::forUser($me)['defaultsByRepo'])->pluck('accountId')->unique()->all())->toBe([$backup->id]);

        return count(DB::getQueryLog());
    };

    Repository::factory()->create(['is_active' => true]);
    $countQueries();
    $forOne = $countQueries();
    Repository::factory()->count(5)->create(['is_active' => true]);

    expect($countQueries())->toBe($forOne);
});

it('gives a thread without a repository the default account, whatever the repositories are set to', function () {
    $me = User::factory()->create();
    $repository = Repository::factory()->create(['is_active' => true]);
    $default = checkedPickerAccount(ClaudeAccount::factory()->for($me, 'owner')->default()->create());
    $routed = checkedPickerAccount(ClaudeAccount::factory()->for($me, 'owner')->create());
    UserRepositorySetting::query()->create(['user_id' => $me->id, 'repo' => $repository->slug, 'claude_account_id' => $routed->id]);

    $defaults = AccountPickerData::forUser($me)['defaultsByRepo'];

    expect($defaults[$repository->slug]['accountId'])->toBe($routed->id)
        ->and($defaults[Repository::WORKSPACE_SLUG]['accountId'])->toBe($default->id);
});
