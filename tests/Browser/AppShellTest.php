<?php

use App\Models\BranchDeployment;
use App\Models\ClaudeAccount;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;

test('the app shell renders the sidebar nav and the command palette opens', function () {
    $this->actingAs(User::factory()->create());
    Repository::factory()->create(['slug' => 'acme/widgets', 'name' => 'Acme Widgets']);
    BranchDeployment::factory()->running()->count(3)->create();

    $page = visit('/repos');

    $page->assertNoJavaScriptErrors();

    // The rail groups the destinations into sections; each section drawer
    // lists its pages, and the thread list is the default.
    $sections = [
        'operations' => ['Repositories', 'Deployments', 'PR reviews'],
        'insights' => ['Analytics', 'Costs', 'Health'],
        'settings' => ['Prompts', 'Skills', 'Connections', 'System'],
    ];

    $page->click('[data-testid="rail-operations"]')
        ->assertVisible('[data-testid="ops-repo-acme/widgets"]')
        ->assertSee('3 running')
        ->assertSee('Quiet');

    foreach ($sections as $section => $labels) {
        $page->click('[data-testid="rail-' . $section . '"]')
            ->assertVisible('[data-testid="section-panel-' . $section . '"]');

        foreach ($labels as $label) {
            $page->assertSee($label);
        }
    }

    // Channels lives in the Settings drawer, which is still open here.
    $page->assertVisible('[data-testid="section-panel-settings"] a[href="/channels"]');

    $page->assertSee('Account')
        ->assertSee('Agent')
        ->assertSee('Workspace')
        ->assertDontSee('Your profile, prompts')
        ->click('[data-testid="section-panel-collapse"]')
        ->assertAttribute('[data-testid="sidebar-panel"]', 'aria-hidden', 'true');

    $page->keys('[data-testid="app-shell"]', ['Meta+k']);

    $page->assertVisible('[data-testid="app-palette"]');

    // The palette lists every destination, so Channels is reachable from
    // any page.
    $page->assertVisible('[data-testid="palette-action-go-channels"]');

    $page->assertNoJavaScriptErrors();
});

test('the sidebar shows the Yak brand lockup', function () {
    $this->actingAs(User::factory()->create());

    $page = visit('/threads/log');

    $page->assertVisible('[data-testid="app-brand"]')
        ->assertMissing('[data-testid="mobile-nav-trigger"]')
        ->assertNoJavaScriptErrors();
});

test('on a phone the sidebar folds into a top bar, a floating tab bar and a navigation drawer', function () {
    $this->actingAs(User::factory()->create());

    $page = visit('/threads/new')->on()->mobile();

    // The desktop sidebar is hidden below `lg` and there is no app bar; the
    // floating bar carries the daily pages plus the More slot that opens the
    // drawer, and the drawer carries search.
    $page->assertMissing('[data-testid="sidebar"]')
        ->assertVisible('[data-testid="mobile-tab-bar"]')
        ->assertVisible('[data-testid="mobile-tab-tasks"][aria-current="page"]')
        ->assertVisible('[data-testid="mobile-tab-reviews"]')
        ->assertVisible('[data-testid="mobile-tab-repos"]')
        ->assertMissing('[data-testid="mobile-nav"]')
        ->click('[data-testid="mobile-nav-trigger"]')
        ->assertVisible('[data-testid="mobile-nav"]')
        ->assertVisible('[data-testid="mobile-section-switcher"]')
        ->click('[data-testid="mobile-section-insights"]')
        ->assertVisible('[data-testid="mobile-nav"] a[href="/health"]')
        ->click('[data-testid="mobile-section-operations"]')
        ->assertVisible('[data-testid="mobile-nav"] a[href="/repos"]')
        ->click('[data-testid="mobile-nav"] a[href="/repos"]')
        ->assertPathIs('/repos')
        ->assertMissing('[data-testid="mobile-nav"]')
        ->assertVisible('[data-testid="mobile-tab-repos"][aria-current="page"]')
        ->assertNoJavaScriptErrors();
});

test('on a phone the round button opens the new thread dialog from any page', function () {
    $user = User::factory()->create();
    Repository::factory()->create(['is_default' => true]);
    ClaudeAccount::factory()->default()->create(['owner_user_id' => $user->id, 'validated_at' => now()]);
    $this->actingAs($user);

    $page = visit('/repos')->on()->mobile();

    clickWhenReady($page, '[data-testid="tab-new-task"]')
        ->assertVisible('[data-testid="new-thread-dialog"]')
        ->assertVisible('[data-testid="start-thread-description"]')
        ->assertNoJavaScriptErrors();
});

test('clicking the search button opens the command palette', function () {
    $this->actingAs(User::factory()->create());

    $page = visit('/threads/new');

    $page->assertMissing('[data-testid="thread-search"]')
        ->assertVisible('[data-testid="thread-search-button"]')
        ->click('[data-testid="thread-search-button"]')
        ->assertVisible('[data-testid="app-palette"]')
        ->assertNoJavaScriptErrors();
});

test('a long list of sub-threads scrolls inside the sidebar and never makes the page itself scroll', function () {
    $viewer = User::factory()->create();
    $root = Thread::factory()->create(['created_by_user_id' => $viewer->id, 'status' => 'open']);
    $children = Thread::factory()->count(60)->child($root)->create();
    $this->actingAs($viewer);

    $row = "document.querySelector('[data-testid=\"thread-row-{$children->last()->public_id}\"]')";

    visit(route('threads.show', $root))
        ->resize(1280, 800)
        ->assertPresent('[data-testid="thread-row-' . $children->last()->public_id . '"]')
        ->assertScript("{$row}.closest('.overflow-y-auto').scrollHeight > window.innerHeight", true)
        ->assertScript('document.documentElement.scrollHeight - document.documentElement.clientHeight', 0)
        ->assertNoJavaScriptErrors();
});
