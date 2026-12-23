<?php

use App\Models\Prompt;
use App\Models\User;

it('opens a prompt in the real editor, changes it and saves it', function () {
    $this->actingAs(User::factory()->create());

    $page = visit(route('prompts.show', 'tasks-risk-profile'))
        ->assertSee('Repository Concerns')
        ->assertPresent('[data-testid="prompt-editor"] .cm-content')
        ->click('[data-testid="prompt-editor"] .cm-content')
        ->keys('[data-testid="prompt-editor"] .cm-content', 'ControlOrMeta+End')
        ->keys('[data-testid="prompt-editor"] .cm-content', 'x')
        ->click('[data-testid="save-button"]')
        ->assertNoJavascriptErrors();
    waitUntilSeen($page, 'Saved.');

    waitUntilStored(fn () => expect((string) Prompt::where('slug', 'tasks-risk-profile')->first()?->content)->toEndWith('x'));
});
