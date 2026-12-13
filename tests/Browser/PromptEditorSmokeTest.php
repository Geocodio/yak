<?php

use App\Models\Repository;
use App\Models\User;

test('repository risk prompt uses the existing prompt editor', function () {
    $this->actingAs(User::factory()->create());
    visit(route('prompts.show', 'tasks-risk-profile'))
        ->assertSee('Repository Concerns')
        ->assertPresent('[data-testid="prompt-editor"]')
        ->assertNoJavaScriptErrors();
});

test('repository review settings link to the concerns prompt', function () {
    $this->actingAs(User::factory()->create());
    $repo = Repository::factory()->create(['pr_review_enabled' => true]);
    visit(route('repos.settings.show', ['repository' => $repo, 'section' => 'review']))
        ->assertSee('Edit concerns prompt')
        ->assertNoJavaScriptErrors();
});

test('prompts page renders and CodeMirror mounts', function () {
    $this->actingAs(User::factory()->create());

    $page = visit(route('prompts'));

    $page->assertNoJavaScriptErrors();
    $page->assertSee('System Rules');
    $page->assertSee('Variables');
    // The editor surface is CodeMirror's mount point. If it initialized
    // without errors, assertNoJavaScriptErrors above passed.
    $page->assertPresent('[data-testid="prompt-editor"]');
});

test('prompts page has no accessibility issues', function () {
    $this->actingAs(User::factory()->create());

    $page = visit(route('prompts'));

    $page->assertNoAccessibilityIssues();
});

test('selecting a different prompt loads its content', function () {
    $this->actingAs(User::factory()->create());

    $page = visit(route('prompts'));

    clickWhenReady($page, '[data-testid="prompt-item-tasks-linear-fix"]');

    $page->assertSee('Linear Fix');
});

test('toggling the diff view renders the merge editor', function () {
    $this->actingAs(User::factory()->create());

    $page = visit(route('prompts'));

    clickWhenReady($page, '[data-testid="toggle-diff"]');

    $page->assertPresent('[data-testid="prompt-diff"]');
});

test('on a phone the prompt editor is an edit or preview toggle and never scrolls sideways', function () {
    $this->actingAs(User::factory()->create());

    $page = visit('/prompts')->on()->mobile()
        ->assertVisible('[data-testid="prompt-pane-toggle"]')
        ->assertVisible('[data-testid="prompt-editor"]')
        ->assertMissing('[data-testid="prompt-preview"]:visible')
        ->click('[data-testid="prompt-pane-preview"]')
        ->assertVisible('[data-testid="prompt-preview"]')
        ->assertMissing('[data-testid="prompt-editor"]:visible')
        ->assertNoJavaScriptErrors();

    expect($page->script('document.documentElement.scrollWidth <= window.innerWidth'))->toBeTrue();
});
