<?php

use App\Jobs\RefreshRemoteReadJob;
use App\Models\ClaudeAccount;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/** Starts a thread with three repositories from the start page, and lands on it. */
it('starts a thread with three repositories and opens it', function () {
    $keyPair = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_pkey_export($keyPair, $privateKey);
    config()->set('yak.channels.github.app_id', '999');
    config()->set('yak.channels.github.private_key', $privateKey);
    config()->set('yak.channels.github.installation_id', 42);
    Http::fake([
        'api.github.com/app/installations/42/access_tokens' => fn (Request $request) => Http::response(['token' => 'ghs_x', 'expires_at' => now()->addHour()->toIso8601String()], 201),
        'api.github.com/repos/*/installation' => Http::response(['id' => 42]),
        'api.github.com/repos/*' => Http::response(['description' => null, 'topics' => []]),
    ]);
    // The access check of each added repository is a background read.
    Queue::fake()->except(RefreshRemoteReadJob::class);

    $user = User::factory()->create();
    Repository::factory()->create(['slug' => 'acme/api', 'is_default' => true]);
    Repository::factory()->create(['slug' => 'acme/web']);
    Repository::factory()->create(['slug' => 'acme/docs']);
    ClaudeAccount::factory()->default()->create(['owner_user_id' => $user->id, 'validated_at' => now()]);
    $this->actingAs($user);

    visit(route('threads.new'))
        ->type('[data-testid="start-thread-description"]', 'Rename the invoice endpoint everywhere')
        ->click('[data-testid="add-repo"]')
        ->click('acme/web')
        ->click('[data-testid="add-repo"]')
        ->click('acme/docs')
        ->assertCount('[data-testid="repo-chip"]', 3)
        ->assertSeeIn('[data-testid="expected-pr-count"]', '3 pull requests expected')
        ->click('[data-testid="start-thread-submit"]')
        ->assertVisible('[data-testid="thread-conversation-scroller"]')
        ->assertPathIs('/threads/' . Thread::query()->latest('id')->firstOrFail()->public_id);

    expect(Thread::query()->latest('id')->firstOrFail()->repositories()->count())->toBe(3);
});
