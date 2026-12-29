<?php

use App\Http\Resources\ThreadPageData;
use App\Models\ClaudeAccount;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\User;

it('reports turn, sandbox and share capacity', function (): void {
    config(['yak.threads.awake_cap' => 8, 'yak.threads.person_awake_cap' => 4]);
    $owner = User::factory()->create();
    $account = ClaudeAccount::factory()->system()->create(['max_concurrent_turns' => 16]);
    TaskRun::factory()->create(['claude_account_id' => $account->id, 'account_slot_held_at' => now()]);
    Thread::factory()->paused()->create(['owner_user_id' => $owner->id]);
    Thread::factory()->paused()->create();
    $thread = Thread::factory()->create(['owner_user_id' => $owner->id, 'claude_account_id' => $account->id]);

    expect(ThreadPageData::build($thread, $owner)['capacity'])->toBe([
        'turns' => ['used' => 1, 'limit' => 16],
        'sandboxes' => ['used' => 2, 'limit' => 8],
        'share' => ['used' => 1, 'limit' => 4],
    ]);
});

it('has no capacity without an account, an owner or a limit', function (bool $hasAccount, bool $hasOwner, int $turns, int $awake, int $share): void {
    config(['yak.threads.awake_cap' => $awake, 'yak.threads.person_awake_cap' => $share]);
    $thread = Thread::factory()->create([
        'owner_user_id' => $hasOwner ? User::factory()->create()->id : null,
        'claude_account_id' => $hasAccount ? ClaudeAccount::factory()->system()->create(['max_concurrent_turns' => $turns])->id : null,
    ]);

    expect(ThreadPageData::build($thread, null)['capacity'])->toBeNull();
})->with([
    'no account' => [false, true, 16, 8, 4],
    'no owner' => [true, false, 16, 8, 4],
    'no turn limit' => [true, true, 0, 8, 4],
    'no sandbox limit' => [true, true, 16, 0, 4],
    'no share limit' => [true, true, 16, 8, 0],
]);
