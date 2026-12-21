<?php

use App\Enums\WritingStyle;
use App\Models\Thread;
use App\Models\User;
use App\Services\Settings\WritingStyles;
use Inertia\Testing\AssertableInertia;

beforeEach(function (): void {
    $this->styles = app(WritingStyles::class);
    $this->jane = User::factory()->create();
    $this->priya = User::factory()->create();
});

it('shows a person their own writing style, which starts as the default', function (): void {
    $this->styles->saveFor($this->jane, WritingStyle::Custom, 'Plain', 'Use plain words.');

    $this->actingAs($this->priya)->get(route('settings.agents-md'))->assertInertia(fn (AssertableInertia $page) => $page
        ->where('agentsMd.writingStyle', ['style' => 'default', 'name' => '', 'text' => '', 'editedAt' => null]));

    $this->actingAs($this->jane)->get(route('settings.agents-md'))->assertInertia(fn (AssertableInertia $page) => $page
        ->where('agentsMd.writingStyle.style', 'custom')
        ->where('agentsMd.writingStyle.name', 'Plain'));
});

it('saves a style of the person\'s own without the front matter of an imported file, and keeps it under a built-in one', function (): void {
    $this->actingAs($this->jane)->put(route('settings.writing-style.update'), [
        'style' => 'custom', 'name' => ' Simple Technical ', 'text' => "---\r\nname: Simple Technical\r\nkeep-coding-instructions: false\r\n---\r\n\r\nUse plain words.\r\n", 'editedAt' => null,
    ])->assertSessionHasNoErrors();

    expect($this->styles->of($this->jane->fresh()))->toMatchArray(['style' => 'custom', 'name' => 'Simple Technical', 'text' => 'Use plain words.']);

    $this->put(route('settings.writing-style.update'), ['style' => 'concise', 'name' => 'Simple Technical', 'text' => 'Use plain words.', 'editedAt' => $this->styles->of($this->jane->fresh())['editedAt']])
        ->assertSessionHasNoErrors();

    expect($this->jane->fresh())
        ->writing_style->toBe(WritingStyle::Concise)
        ->writing_style_text->toBe('Use plain words.');
});

it('refuses a style of one\'s own without a name or text, under a name Claude Code uses, or over a newer version', function (array $sent, string $field): void {
    $this->actingAs($this->jane)->put(route('settings.writing-style.update'), [...['style' => 'custom', 'name' => 'Plain', 'text' => 'Be brief.', 'editedAt' => null], ...$sent])
        ->assertSessionHasErrors($field);

    expect($this->jane->fresh()->writing_style)->toBeNull();
})->with([
    'no name' => [['name' => ''], 'name'],
    'a built-in name' => [['name' => 'concise'], 'name'],
    'a name that breaks the file' => [['name' => "Plain\nkeep-coding-instructions: false"], 'name'],
    'no text' => [['text' => ''], 'text'],
    'too long' => [['text' => str_repeat('a', WritingStyles::MAX_LENGTH + 1)], 'text'],
    'an unknown style' => [['style' => 'pirate'], 'style'],
    'an older version' => [['editedAt' => '2026-01-01T00:00:00+00:00'], 'text'],
]);

it('gives a thread the style of the person who started it, whoever writes in it', function (): void {
    $thread = Thread::factory()->create(['created_by_user_id' => $this->jane->id]);
    expect($this->styles->forThread($thread))->toBeNull();

    $this->styles->saveFor($this->jane, WritingStyle::Explanatory, '', '');
    $this->styles->saveFor($this->priya, WritingStyle::Concise, '', '');
    expect($this->styles->forThread($thread->fresh()))->toBe(['name' => 'Explanatory', 'file' => null]);

    $this->styles->saveFor($this->jane->fresh(), WritingStyle::Custom, 'Plain', 'Use plain words.');
    expect($this->styles->forThread($thread->fresh()))->toBe([
        'name' => 'Plain',
        'file' => "---\nname: \"Plain\"\ndescription: Writing style from Yak settings\nkeep-coding-instructions: true\n---\n\nUse plain words.\n",
    ]);
});

it('saves a built-in style while the name of one\'s own is not valid yet', function (): void {
    $this->actingAs($this->jane)->put(route('settings.writing-style.update'), ['style' => 'concise', 'name' => 'concise', 'text' => '', 'editedAt' => null])
        ->assertSessionHasNoErrors();

    expect($this->jane->fresh()->writing_style)->toBe(WritingStyle::Concise)
        ->and($this->styles->forThread(Thread::factory()->create(['created_by_user_id' => $this->jane->id])))->toBe(['name' => 'Concise', 'file' => null]);
});

it('quotes the name in the style file, so a name like True stays a name', function (): void {
    $this->styles->saveFor($this->jane, WritingStyle::Custom, 'True', 'Be brief.');

    expect($this->styles->forThread(Thread::factory()->create(['created_by_user_id' => $this->jane->id]))['file'])->toStartWith("---\nname: \"True\"\n");
});
