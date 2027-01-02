<?php

use App\Enums\RepositoryPermission;
use App\Models\Prompt;
use App\Models\PromptVersion;
use App\Models\Repository;
use App\Models\ReviewTuningSuggestion;
use App\Models\User;
use App\Services\PromptResolver;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

function reviewsG5Prompt(string $slug = 'tasks-setup'): Prompt
{
    return Prompt::where('slug', $slug)->firstOrFail();
}

it('sends a guest to the login page from every prompt, skill and repository config route, and changes nothing', function (): void {
    Queue::fake();
    Process::fake();
    $repository = Repository::factory()->create()->slug;
    $routes = [
        ['get', route('prompts')],
        ['get', route('prompts.show', 'tasks-setup')],
        ['put', route('prompts.update', 'tasks-setup')],
        ['delete', route('prompts.reset', 'tasks-setup')],
        ['post', route('prompts.preview', 'tasks-setup')],
        ['get', route('prompts.versions.show', ['tasks-setup', 1])],
        ['get', route('skills')],
        ['post', route('skills.install')],
        ['patch', route('skills.update', 'x')],
        ['post', route('skills.upgrade', 'x')],
        ['delete', route('skills.destroy', 'x')],
        ['post', route('marketplaces.store')],
        ['post', route('marketplaces.refresh')],
        ['delete', route('marketplaces.destroy', 'x')],
        ['post', route('repos.config.refresh', $repository)],
        ['post', route('repos.config.migrate', $repository)],
    ];

    foreach ($routes as [$method, $url]) {
        $response = $this->{$method}($url, ['content' => 'Mine', 'name' => 'x', 'source' => 'acme/x', 'enabled' => true]);

        expect("{$method} {$url} " . $response->headers->get('Location'))->toBe("{$method} {$url} " . route('login'));
    }

    expect(reviewsG5Prompt()->is_customized)->toBeFalse();
    Queue::assertNothingPushed();
    Process::assertNothingRan();
});

it('opens on the first prompt and shows the chosen one with its sidebar', function (): void {
    $this->actingAs(User::factory()->create());

    $this->get(route('prompts'))->assertRedirect(route('prompts.show', 'system'));
    $this->get(route('prompts.show', 'tasks-setup'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('Prompts/Index')
        ->where('prompt.slug', 'tasks-setup')
        ->where('prompt.label', 'Setup')
        ->where('prompt.customized', false)
        ->where('prompt.content', fn (string $content): bool => str_contains($content, '{{ $repoName }}'))
        ->has('prompts', 2)
        ->where('prompts.0.group', 'High-touch')
        ->has('prompts.0.items')
        ->where('versions', [])
        ->where('suggestion', null));
});

it('answers 404 for a prompt that does not exist', function (): void {
    $this->actingAs(User::factory()->create());

    $this->get(route('prompts.show', 'nope'))->assertNotFound();
    $this->put(route('prompts.update', 'nope'), ['content' => 'x'])->assertNotFound();
    $this->delete(route('prompts.reset', 'nope'))->assertNotFound();
    $this->postJson(route('prompts.preview', 'nope'), ['content' => 'x', 'fixture' => 0])->assertNotFound();
    $this->getJson(route('prompts.versions.show', ['nope', 1]))->assertNotFound();
});

it('saves versions after a baseline of the shipped text, serves them and resets to the default', function (): void {
    $this->actingAs(User::factory()->create());

    $this->put(route('prompts.update', 'tasks-setup'), ['content' => 'Edit 1 {{ $ghost ?? "" }}'])
        ->assertRedirect(route('prompts.show', 'tasks-setup'))->assertSessionHas('success', 'Saved.');
    $this->put(route('prompts.update', 'tasks-setup'), ['content' => 'Edit 2 {{ $repoName }}']);

    $versions = PromptVersion::where('prompt_id', reviewsG5Prompt()->id)->orderBy('version')->get();
    expect(reviewsG5Prompt()->is_customized)->toBeTrue()
        ->and(reviewsG5Prompt()->content)->toBe('Edit 2 {{ $repoName }}')
        ->and($versions->pluck('version')->all())->toBe([1, 2, 3])
        ->and($versions[0]->content)->toContain('{{ $repoName }}')->not->toContain('Edit')
        ->and($versions[2]->content)->toBe('Edit 2 {{ $repoName }}');

    $this->getJson(route('prompts.versions.show', ['tasks-setup', $versions[1]->id]))->assertOk()->assertExactJson(['content' => $versions[1]->content, 'version' => 2]);
    $this->getJson(route('prompts.versions.show', ['system', $versions[1]->id]))->assertNotFound();
    $this->get(route('prompts.show', 'tasks-setup'))->assertInertia(fn (Assert $page) => $page
        ->where('prompt.customized', true)
        ->where('prompt.content', 'Edit 2 {{ $repoName }}')
        ->where('versions.0.number', 3)
        ->where('versions.0.current', true)
        ->where('versions.1.current', false));

    $this->delete(route('prompts.reset', 'tasks-setup'))->assertRedirect(route('prompts.show', 'tasks-setup'));

    expect(reviewsG5Prompt()->is_customized)->toBeFalse()
        ->and(reviewsG5Prompt()->content)->toBeNull();
});

it('names the variables a saved text uses that the prompt does not have', function (): void {
    reviewsG5Prompt()->update(['content' => 'Hello {{ $ghost }} {!! $raw !!} {{ $repoName }}', 'is_customized' => true]);

    $this->actingAs(User::factory()->create())->get(route('prompts.show', 'tasks-setup'))->assertInertia(fn (Assert $page) => $page
        ->where('prompt.unknownVariables', ['ghost', 'raw'])
        ->where('prompt.unusedVariables', fn ($unused): bool => ! collect($unused)->contains('repoName')));
});

it('does not warn about the default setup prompt', function (): void {
    $this->actingAs(User::factory()->create())->get(route('prompts.show', 'tasks-setup'))->assertInertia(fn (Assert $page) => $page
        ->where('prompt.customized', false)
        ->where('prompt.unknownVariables', [])
        ->where('prompt.unusedVariables', []));
});

it('saves nothing when the text is refused', function (): void {
    $this->actingAs(User::factory()->create());

    foreach (['Hello @include("evil")', '@if($repoName', '{{ $repoName->method() }}', ''] as $content) {
        $this->put(route('prompts.update', 'tasks-setup'), ['content' => $content])->assertSessionHasErrors('content');
        session()->forget('errors');
    }

    expect(reviewsG5Prompt()->is_customized)->toBeFalse()
        ->and(PromptVersion::where('prompt_id', reviewsG5Prompt()->id)->count())->toBe(0);
});

it('previews the text against a sample, as text and as HTML, or says why it cannot', function (): void {
    $this->actingAs(User::factory()->create());
    $preview = fn (string $content) => $this->postJson(route('prompts.preview', 'tasks-setup'), ['content' => $content, 'fixture' => 0])->assertOk();

    $preview('Setup for {{ $repoName }}.')->assertExactJson(['ok' => true, 'body' => 'Setup for acme/billing.', 'bodyHtml' => "<p>Setup for acme/billing.</p>\n"]);
    $preview("Setup for **{{ \$repoName }}**.\n\n- one\n- two")
        ->assertJsonPath('bodyHtml', fn (string $html): bool => str_contains($html, '<strong>acme/billing</strong>') && str_contains($html, '<li>one</li>'));
    $preview('{{ $repoName->method() }}')->assertJsonPath('ok', false);
    $preview('@php(1)')->assertExactJson(['ok' => false, 'error' => 'Directive @php is not allowed in prompts.']);
});

it('offers and applies a tuning suggestion for an admin only, and only on the prompt it is for', function (): void {
    $find = trim((string) strtok(app(PromptResolver::class)->fileContent('tasks-review'), "\n"));
    $suggestion = ReviewTuningSuggestion::factory()->prompt()->create(['change' => ['prompt' => 'tasks-review', 'edits' => [['find' => $find, 'replace' => "{$find} Skip nits."]]]]);
    $url = fn (string $slug): string => route('prompts.show', [$slug, 'suggestion' => $suggestion->id]);
    $save = fn (string $slug) => $this->put(route('prompts.update', $slug), ['content' => 'Mine', 'suggestion' => $suggestion->id])->assertSessionHas('success');

    $this->actingAs(User::factory()->create(['is_admin' => false]));
    $this->get($url('tasks-review'))->assertInertia(fn (Assert $page) => $page->where('suggestion', null));
    $save('tasks-review');
    expect($suggestion->refresh()->state)->toBe('new');

    $admin = User::factory()->create(['is_admin' => true]);
    $this->actingAs($admin);
    reviewsG5Prompt('tasks-review')->update(['is_customized' => false, 'content' => null]);
    $this->get($url('tasks-setup'))->assertInertia(fn (Assert $page) => $page->where('suggestion', null));
    $this->get($url('tasks-review'))->assertInertia(fn (Assert $page) => $page
        ->where('suggestion.id', $suggestion->id)
        ->where('suggestion.content', fn (string $content): bool => str_contains($content, 'Skip nits.')));
    $save('tasks-setup');
    expect($suggestion->refresh()->state)->toBe('new');

    $save('tasks-review');
    expect($suggestion->refresh()->state)->toBe('applied')
        ->and($suggestion->applied_by_user_id)->toBe($admin->id);
});

it('offers a suggestion for one repository to an admin who can open it', function (bool $canOpen): void {
    $repository = Repository::factory()->create(['slug' => 'acme/web']);
    $admin = User::factory()->create(['is_admin' => true]);
    $find = trim((string) strtok(app(PromptResolver::class)->fileContent('tasks-review'), "\n"));
    $suggestion = ReviewTuningSuggestion::factory()->prompt()->create(['scope' => 'acme/web', 'change' => ['prompt' => 'tasks-review', 'edits' => [['find' => $find, 'replace' => "{$find} Skip nits."]]]]);
    letOpen($repository, RepositoryPermission::Read, $canOpen ? $admin : User::factory()->create());
    askGitHubWhoOpensRepositories();
    $this->actingAs($admin);

    $this->get(route('prompts.show', ['tasks-review', 'suggestion' => $suggestion->id]))->assertInertia(fn (Assert $page) => $canOpen ? $page->where('suggestion.id', $suggestion->id) : $page->where('suggestion', null));
    $this->put(route('prompts.update', 'tasks-review'), ['content' => 'Mine', 'suggestion' => $suggestion->id])->assertSessionHas('success');

    expect($suggestion->refresh()->state)->toBe($canOpen ? 'applied' : 'new');
})->with([true, false]);
