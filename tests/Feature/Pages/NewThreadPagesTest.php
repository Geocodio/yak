<?php

use App\Models\ClaudeAccount;
use App\Models\Repository;
use App\Models\User;
use App\Models\UserRepositorySetting;
use Tests\Support\SavedPage;

/*
 * The new-thread page in the states the server builds, saved for the page tests in tests/Pages/new-thread.
 * UPDATE_PAGE_FIXTURES=1 saves them again.
 */
beforeEach(function (): void {
    SavedPage::start();
    $this->jane = User::factory()->create(['name' => 'Jane Cooper', 'email' => 'jane@example.com']);
    $this->actingAs($this->jane);
});

it('saves the new-thread page with three repositories and two accounts', function (): void {
    Repository::factory()->create(['slug' => 'acme/app', 'is_default' => true]);
    Repository::factory()->create(['slug' => 'acme/site']);
    Repository::factory()->create(['slug' => 'acme/api']);
    ClaudeAccount::factory()->default()->create(['owner_user_id' => $this->jane->id, 'name' => 'Main', 'validated_at' => now()]);
    ClaudeAccount::factory()->create(['owner_user_id' => $this->jane->id, 'name' => 'Spare', 'validated_at' => now()]);

    SavedPage::matches('new-thread/ready', $this->get(route('threads.new')));
});

it('saves the new-thread page when only the shared account is there', function (): void {
    Repository::factory()->create(['slug' => 'acme/app', 'is_default' => true]);
    ClaudeAccount::factory()->system()->create(['name' => 'Yak Acme', 'validated_at' => now()]);

    SavedPage::matches('new-thread/shared-account', $this->get(route('threads.new')));
});

it('saves the new-thread page when the default account of the repository needs a new secret', function (): void {
    $repository = Repository::factory()->create(['slug' => 'acme/app', 'is_default' => true]);
    $expired = ClaudeAccount::factory()->expired()->create(['owner_user_id' => $this->jane->id, 'name' => 'Old', 'validated_at' => now()]);
    ClaudeAccount::factory()->default()->create(['owner_user_id' => $this->jane->id, 'name' => 'Fresh', 'validated_at' => now()]);
    UserRepositorySetting::query()->create(['user_id' => $this->jane->id, 'repo' => $repository->slug, 'claude_account_id' => $expired->id]);

    SavedPage::matches('new-thread/broken-default', $this->get(route('threads.new')));
});

it('saves the new-thread page when every account is unusable', function (): void {
    Repository::factory()->create(['slug' => 'acme/app', 'is_default' => true]);
    ClaudeAccount::factory()->system()->expired()->create(['validated_at' => now()]);

    SavedPage::matches('new-thread/no-account', $this->get(route('threads.new')));
});

it('saves the new-thread page while the repository is being set up', function (): void {
    Repository::factory()->pendingSetup()->create(['slug' => 'acme/app', 'is_default' => true]);
    ClaudeAccount::factory()->default()->create(['owner_user_id' => $this->jane->id, 'validated_at' => now()]);

    SavedPage::matches('new-thread/setting-up', $this->get(route('threads.new')));
});
