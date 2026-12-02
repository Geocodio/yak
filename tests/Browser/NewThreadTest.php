<?php

use App\Enums\ThreadBlockReason;
use App\Models\ClaudeAccount;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use App\Models\UserRepositorySetting;

it('starts a thread with the account and model pickers', function () {
    $user = User::factory()->create();
    Repository::factory()->create(['slug' => 'acme/widgets', 'is_default' => true]);
    ClaudeAccount::factory()->default()->create(['owner_user_id' => $user->id, 'name' => 'Main', 'validated_at' => now()]);
    $other = ClaudeAccount::factory()->create(['owner_user_id' => $user->id, 'name' => 'Spare', 'validated_at' => now()]);
    $this->actingAs($user);

    visit(route('threads.new'))
        ->assertAttribute('[data-testid="start-thread-description"]', 'placeholder', 'What should Yak do? Say what is wrong or what you want, and where to look if you know.')
        ->assertDontSee('What should Yak work on?')
        ->type('[data-testid="start-thread-description"]', 'Fix the flaky checkout test')
        ->click('[aria-label="Claude account"]')
        ->click('Spare')
        ->click('[data-testid="composer-model"]')
        ->click('[data-testid="composer-model-haiku"]')
        ->click('[data-testid="start-thread-submit"]')
        ->assertPathBeginsWith('/threads/')
        ->assertSeeIn('[data-testid="thread-message-pending"], [data-testid="thread-message"]', 'Fix the flaky checkout test');

    $thread = Thread::query()->latest('id')->firstOrFail();
    expect($thread->claude_account_id)->toBe($other->id)->and($thread->model)->toBe('haiku');
});

it('shows the approved start controls', function () {
    $user = User::factory()->create();
    Repository::factory()->create(['slug' => 'acme/widgets', 'is_default' => true]);
    ClaudeAccount::factory()->default()->create(['owner_user_id' => $user->id, 'validated_at' => now()]);
    $this->actingAs($user);

    visit(route('threads.new'))
        ->assertSee('Start change')
        ->assertDontSee('Start thread')
        ->click('[data-testid="start-mode-research"]')
        ->assertSee('Start research')
        ->assertSeeIn('[data-testid="start-thread-form"]', '⌘');
});

it('shows Pick a repo and a disabled button when no repo is chosen', function () {
    $user = User::factory()->create();
    Repository::factory()->create(['slug' => 'acme/widgets', 'is_default' => false]);
    Repository::factory()->create(['slug' => 'acme/gadgets', 'is_default' => false]);
    ClaudeAccount::factory()->default()->create(['owner_user_id' => $user->id, 'validated_at' => now()]);
    $this->actingAs($user);

    visit(route('threads.new'))
        ->assertSee('Pick a repo')
        ->assertAttribute('[data-testid="start-thread-description"]', 'placeholder', 'What should Yak do? Say what is wrong or what you want, and where to look if you know.')
        ->assertDisabled('[data-testid="start-thread-submit"]');
});

it('still submits with Cmd/Ctrl+Enter', function (string $chord) {
    $user = User::factory()->create();
    Repository::factory()->create(['slug' => 'acme/widgets', 'is_default' => true]);
    ClaudeAccount::factory()->default()->create(['owner_user_id' => $user->id, 'validated_at' => now()]);
    $this->actingAs($user);

    visit(route('threads.new'))
        ->type('[data-testid="start-thread-description"]', 'Fix the flaky checkout test')
        ->keys('[data-testid="start-thread-description"]', $chord)
        ->assertPathBeginsWith('/threads/');
})->with(['Meta+Enter', 'Control+Enter']);

it('shows How accounts work and no input tips under the composer', function () {
    $user = User::factory()->create();
    Repository::factory()->create(['slug' => 'acme/widgets', 'is_default' => true]);
    ClaudeAccount::factory()->default()->create(['owner_user_id' => $user->id, 'validated_at' => now()]);
    $this->actingAs($user);

    visit(route('threads.new'))
        ->assertSee('How accounts work')
        ->assertDontSee('Yak makes the change and opens a pull request for you to review.')
        ->assertDontSee('Type @ to pick a repo.')
        ->assertDontSee('Paste or drop screenshots and files.')
        ->assertMissing('[data-testid="start-thread-footer"]');
});

it('opens a repository picker when @ is typed and applies the pick', function () {
    $user = User::factory()->create();
    Repository::factory()->create(['slug' => 'acme/widgets', 'is_default' => true]);
    Repository::factory()->create(['slug' => 'acme/gadgets']);
    ClaudeAccount::factory()->default()->create(['owner_user_id' => $user->id, 'validated_at' => now()]);
    $this->actingAs($user);

    visit(route('home'))
        ->assertSeeIn('[data-testid="start-thread-repo"]', 'widgets')
        ->type('[data-testid="start-thread-description"]', 'Fix the cart @')
        ->assertVisible('[data-testid="at-repo-menu"]')
        ->assertSeeIn('[data-testid="at-repo-menu"]', 'acme/gadgets')
        ->type('[data-testid="start-thread-description"]', 'Fix the cart @gad')
        ->click('[data-testid="at-repo-option"]')
        ->assertMissing('[data-testid="at-repo-menu"]')
        ->assertSeeIn('[data-testid="start-thread-repo"]', 'gadgets')
        ->assertValue('[data-testid="start-thread-description"]', 'Fix the cart @acme/gadgets ')
        ->assertSeeIn('[data-testid="repo-mention"]', '@acme/gadgets')
        ->keys('[data-testid="start-thread-description"]', ['Backspace', 'Backspace'])
        ->assertValue('[data-testid="start-thread-description"]', 'Fix the cart ')
        ->assertMissing('[data-testid="repo-mention"]');
});

it('makes the first @ pick the primary repository and adds later picks next to it', function () {
    $user = User::factory()->create();
    Repository::factory()->create(['slug' => 'acme/widgets', 'is_default' => true]);
    Repository::factory()->create(['slug' => 'acme/gadgets']);
    Repository::factory()->create(['slug' => 'acme/docs']);
    ClaudeAccount::factory()->default()->create(['owner_user_id' => $user->id, 'validated_at' => now()]);
    $this->actingAs($user);

    visit(route('home'))
        ->type('[data-testid="start-thread-description"]', 'Move @gad')
        ->click('[data-testid="at-repo-option"]')
        ->assertSeeIn('[data-testid="start-thread-repo"]', 'gadgets')
        ->append('[data-testid="start-thread-description"]', 'into @doc')
        ->click('[data-testid="at-repo-option"]')
        ->assertValue('[data-testid="start-thread-description"]', 'Move @acme/gadgets into @acme/docs ')
        ->assertCount('[data-testid="repo-mention"]', 2)
        ->assertSeeIn('[data-testid="start-thread-repo"]', 'gadgets')
        ->assertCount('[data-testid="repo-chip"]', 2)
        ->assertSee('acme/docs');
});

it('falls back to the shared account when the user has none of their own', function () {
    $user = User::factory()->create();
    Repository::factory()->create(['slug' => 'acme/widgets', 'is_default' => true]);
    ClaudeAccount::factory()->system()->create(['name' => 'Yak Geocodio', 'validated_at' => now()]);
    $this->actingAs($user);

    visit(route('threads.new'))
        ->assertSee('You have no Claude account yet, so this task runs on the shared account Yak Geocodio.')
        ->assertSee('Add your own')
        ->assertMissing('[data-testid="new-thread-no-account"]')
        ->type('[data-testid="start-thread-description"]', 'Fix the flaky checkout test')
        ->assertEnabled('[data-testid="start-thread-submit"]')
        ->click('[data-testid="start-thread-submit"]')
        ->assertPathBeginsWith('/threads/');
});

it('shows the connect-an-account state instead of the form when every account is unusable', function () {
    $user = User::factory()->create();
    Repository::factory()->create(['slug' => 'acme/widgets', 'is_default' => true]);
    ClaudeAccount::factory()->system()->expired()->create(['validated_at' => now()]);
    $this->actingAs($user);

    visit(route('threads.new'))
        ->assertVisible('[data-testid="new-thread-no-account"]')
        ->assertSee('Connect a Claude account')
        ->assertMissing('[data-testid="start-thread-description"]')
        ->click('[data-testid="new-thread-add-account"]')
        ->assertSee('claude setup-token');
});

it('shows the add-a-repository state instead of the form when no repository exists', function () {
    $this->actingAs(User::factory()->create());

    visit(route('threads.new'))
        ->assertVisible('[data-testid="new-thread-no-repository"]')
        ->assertSee('Add a repository first')
        ->assertMissing('[data-testid="start-thread-description"]')
        ->click('[data-testid="new-thread-add-repository"]')
        ->assertPathIs('/repos/create');
});

it('shows a setup strip and queues the change while the repository is being set up', function () {
    $user = User::factory()->create();
    Repository::factory()->pendingSetup()->create(['slug' => 'acme/widgets', 'is_default' => true]);
    ClaudeAccount::factory()->default()->create(['owner_user_id' => $user->id, 'validated_at' => now()]);
    $this->actingAs($user);

    visit(route('threads.new'))
        ->assertVisible('[data-testid="new-thread-repo-setting-up"]')
        ->assertSee('Setting up acme/widgets')
        ->assertSee('Your thread starts as soon as it is ready.')
        ->assertSee('Queue change')
        ->type('[data-testid="start-thread-description"]', 'Fix the flaky checkout test')
        ->click('[data-testid="start-thread-submit"]')
        ->assertPathBeginsWith('/threads/');

    expect(Thread::query()->latest('id')->firstOrFail()->blocked_reason)->toBe(ThreadBlockReason::WaitingForRepository);
});

it('does not offer to queue when the repository setup failed', function () {
    $user = User::factory()->create();
    Repository::factory()->pendingSetup()->create(['slug' => 'acme/widgets', 'is_default' => true, 'setup_status' => 'failed']);
    ClaudeAccount::factory()->default()->create(['owner_user_id' => $user->id, 'validated_at' => now()]);
    $this->actingAs($user);

    visit(route('threads.new'))
        ->assertVisible('[data-testid="new-thread-repo-setup-failed"]')
        ->assertSee('Setup failed for acme/widgets')
        ->assertSee('Open repository')
        ->type('[data-testid="start-thread-description"]', 'Fix the flaky checkout test')
        ->assertDisabled('[data-testid="start-thread-submit"]');
});

it('leaves the normal form untouched when the repository is ready', function () {
    $user = User::factory()->create();
    Repository::factory()->create(['slug' => 'acme/widgets', 'is_default' => true]);
    ClaudeAccount::factory()->default()->create(['owner_user_id' => $user->id, 'validated_at' => now()]);
    $this->actingAs($user);

    visit(route('threads.new'))
        ->assertMissing('[data-testid="new-thread-repo-setting-up"]')
        ->assertMissing('[data-testid="new-thread-no-repository"]')
        ->assertMissing('[data-testid="new-thread-no-account"]')
        ->assertSee('Start change');
});

it('names the broken repo default and the account the task runs on', function () {
    $user = User::factory()->create();
    $repository = Repository::factory()->create(['slug' => 'acme/widgets', 'is_default' => true]);
    $expired = ClaudeAccount::factory()->expired()->create(['owner_user_id' => $user->id, 'name' => 'Old', 'validated_at' => now()]);
    ClaudeAccount::factory()->default()->create(['owner_user_id' => $user->id, 'name' => 'Fresh', 'validated_at' => now()]);
    UserRepositorySetting::query()->create(['user_id' => $user->id, 'repo' => $repository->slug, 'claude_account_id' => $expired->id]);
    $this->actingAs($user);

    visit(route('threads.new'))
        ->assertSee('Your default for this repo, Old, needs a new secret, so this task runs on your default account, Fresh.')
        ->assertSee('Replace the secret');
});

it('shows the start-failed banner when the start is rejected', function () {
    $user = User::factory()->create();
    Repository::factory()->create(['slug' => 'acme/widgets', 'is_default' => true]);
    ClaudeAccount::factory()->default()->create(['owner_user_id' => $user->id, 'validated_at' => now()]);
    $this->actingAs($user);

    $page = visit(route('threads.new'))->assertSee('Start change');
    Repository::query()->update(['setup_status' => 'failed']);

    $page->type('[data-testid="start-thread-description"]', 'Fix the flaky checkout test')
        ->click('[data-testid="start-thread-submit"]')
        ->assertSee('Yak could not start the task.')
        ->assertSee('Setup failed for acme/widgets')
        ->assertVisible('[data-testid="start-thread-error"]');
});

it('shows the add-a-repository state in the dialog and closes it with Not now', function () {
    $this->actingAs(User::factory()->create());

    visit('/')
        ->click('[data-testid="new-thread"]')
        ->assertVisible('[data-testid="new-thread-no-repository"]')
        ->click('[data-testid="new-thread-not-now"]')
        ->assertMissing('[data-testid="new-thread-dialog"]');
});

it('opens the account dialog in place from the dialog state', function () {
    $user = User::factory()->create();
    Repository::factory()->create(['slug' => 'acme/widgets', 'is_default' => true]);
    $this->actingAs($user);

    visit('/')
        ->click('[data-testid="new-thread"]')
        ->assertVisible('[data-testid="new-thread-no-account"]')
        ->click('[data-testid="new-thread-add-account"]')
        ->assertSee('claude setup-token')
        ->assertPathIs('/');
});

it('opens a pasted screenshot from its draft tile in the lightbox on the new-thread form', function () {
    $user = User::factory()->create();
    Repository::factory()->create(['slug' => 'acme/widgets', 'is_default' => true]);
    ClaudeAccount::factory()->default()->create(['owner_user_id' => $user->id, 'validated_at' => now()]);
    $this->actingAs($user);

    $page = visit(route('threads.new'))->assertVisible('[data-testid="start-thread-description"]');
    $page->script(<<<'JS'
        (() => {
            const png = Uint8Array.from(atob('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='), (c) => c.charCodeAt(0));
            const transfer = new DataTransfer();
            transfer.items.add(new File([png], 'chart.png', { type: 'image/png' }));
            document.querySelector('[data-testid="start-thread-description"]').dispatchEvent(new ClipboardEvent('paste', { clipboardData: transfer, bubbles: true, cancelable: true }));
        })()
    JS);

    $page->click('[data-testid="draft-attachment"] button[aria-label^="View"]')
        ->assertVisible('[data-testid="media-lightbox"]')
        ->keys('[data-testid="media-lightbox"]', 'Escape')
        ->assertMissing('[data-testid="media-lightbox"]')
        ->assertNoJavaScriptErrors();
});

it('keeps a selection made right after an @ pick, so replacing the text does not double it', function () {
    $user = User::factory()->create();
    Repository::factory()->create(['slug' => 'acme/gadgets', 'is_default' => true]);
    ClaudeAccount::factory()->default()->create(['owner_user_id' => $user->id, 'validated_at' => now()]);
    $this->actingAs($user);

    // Pick, let React commit, select everything, wait a frame, then type over the selection: the steps of a paste over the whole text, or of Playwright's fill.
    $pickThenReplace = <<<'JS'
    (async () => {
        const field = document.querySelector('[data-testid="start-thread-description"]');
        document.querySelector('[data-testid="at-repo-option"]').dispatchEvent(new MouseEvent('mousedown', { bubbles: true, cancelable: true }));
        await new Promise((resolve) => setTimeout(resolve, 0));
        field.focus();
        field.setSelectionRange(0, field.value.length);
        await new Promise((resolve) => requestAnimationFrame(resolve));
        document.execCommand('insertText', false, field.value + 'into it');
    })()
    JS;

    $page = visit(route('home'))->type('[data-testid="start-thread-description"]', 'Move @gad');
    $page->script($pickThenReplace);
    $page->wait(0.5)
        ->assertValue('[data-testid="start-thread-description"]', 'Move @acme/gadgets into it')
        ->assertNoJavaScriptErrors();
});
