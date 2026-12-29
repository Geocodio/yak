<?php

use App\Jobs\Repositories\OpenReviewRulePullRequestJob;
use App\Models\Prompt;
use App\Models\PrReview;
use App\Models\PrReviewFinding;
use App\Models\PrReviewRating;
use App\Models\PrTeammateReviewThread;
use App\Models\Repository;
use App\Models\ReviewTuningSuggestion;
use App\Models\User;
use App\Models\YakTask;
use App\Services\DeepReview\DeepReviewSettings;
use App\Services\PromptResolver;
use App\Services\ReviewTuning\ReviewTuningMetrics;
use App\Services\ReviewTuning\ReviewTuningSuggestions;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->admin = User::factory()->create(['is_admin' => true]);
    $this->member = User::factory()->create(['is_admin' => false]);
    $this->repository = Repository::factory()->create(['slug' => 'acme/api', 'github_full_name' => 'acme/api', 'pr_review_enabled' => true, 'is_active' => true]);
    $this->task = YakTask::factory()->create();
});

/**
 * @param  array<string, mixed>  $overrides
 */
function suggestionJson(array $overrides = []): string
{
    $suggestion = $overrides + ['scope' => 'global', 'kind' => 'tier', 'title' => 'Raise the threshold', 'why' => 'Large changes found nothing (finding:1).', 'evidence' => ['finding:1', 'rating:9'], 'change' => ['values' => ['large_change_lines' => 1500]]];

    return "Here it is:\n```json\n" . json_encode(['suggestions' => [$suggestion]]) . "\n```";
}

it('keeps a valid suggestion of every kind', function () {
    $json = json_encode(['suggestions' => [
        ['scope' => 'global', 'kind' => 'prompt', 'title' => 'Stop style nits', 'why' => 'Noise (finding:3).', 'evidence' => ['finding:3'], 'change' => ['prompt' => 'tasks-review', 'edits' => [['find' => 'a', 'replace' => 'b']]]],
        ['scope' => 'acme/api', 'kind' => 'deep_review', 'title' => 'Drop the tests specialist here', 'why' => 'Refuted (candidate:4).', 'evidence' => ['candidate:4'], 'change' => ['values' => ['specialists' => ['tests' => ['enabled' => false]]]]],
        ['scope' => 'global', 'kind' => 'tier', 'title' => 'Raise it', 'why' => 'Why (pr:acme/api#4).', 'evidence' => ['pr:acme/api#4'], 'change' => ['values' => ['large_change_lines' => 2000, 'risk_trigger' => false]]],
        ['scope' => 'acme/api', 'kind' => 'path_excludes', 'title' => 'Skip generated code', 'why' => 'Noise (miss:2).', 'evidence' => ['miss:2'], 'change' => ['patterns' => ['clients/**']]],
    ]]);

    $kept = app(ReviewTuningSuggestions::class)->store($this->task, $json);

    expect($kept)->toHaveCount(4)
        ->and($kept->pluck('state')->unique()->all())->toBe(['new'])
        ->and($kept[1]->change)->toBe(['values' => ['specialists' => ['tests' => ['enabled' => false]]]])
        ->and($kept[3]->change)->toBe(['patterns' => ['clients/**']])
        ->and(ReviewTuningSuggestion::query()->where('yak_task_id', $this->task->id)->count())->toBe(4);
});

it('drops a suggestion that breaks a rule and keeps the others', function (array $overrides) {
    $json = json_encode(['suggestions' => [
        json_decode(trim(str_replace(["```json\n", "\n```", "Here it is:\n"], '', suggestionJson($overrides))), true)['suggestions'][0],
        json_decode(trim(str_replace(["```json\n", "\n```", "Here it is:\n"], '', suggestionJson())), true)['suggestions'][0],
    ]]);

    expect(app(ReviewTuningSuggestions::class)->store($this->task, $json))->toHaveCount(1);
})->with([
    'unknown scope' => [['scope' => 'acme/ghost']],
    'unknown kind' => [['kind' => 'magic']],
    'no evidence' => [['evidence' => []]],
    'evidence that is not an id' => [['evidence' => ['trust me']]],
    'no title' => [['title' => ' ']],
    'a prompt Yak does not edit' => [['kind' => 'prompt', 'change' => ['prompt' => 'system', 'edits' => [['find' => 'a', 'replace' => 'b']]]]],
    'a prompt edit without text to find' => [['kind' => 'prompt', 'change' => ['prompt' => 'tasks-review', 'edits' => [['find' => '', 'replace' => 'b']]]]],
    'a repository rule for a prompt that does not read it' => [['scope' => 'acme/api', 'kind' => 'prompt', 'change' => ['prompt' => 'agents-concern-classifier', 'edits' => [['find' => 'a', 'replace' => 'b']]]]],
    'path filters without a repository' => [['kind' => 'path_excludes', 'change' => ['patterns' => ['a/**']]]],
    'a tier change of nothing known' => [['change' => ['values' => ['colour' => 'blue']]]],
    'a deep review change of an unknown specialist' => [['kind' => 'deep_review', 'change' => ['values' => ['specialists' => ['astrology' => ['enabled' => true]]]]]],
]);

it('refuses an answer that is not the JSON object', function (string $output) {
    expect(fn () => app(ReviewTuningSuggestions::class)->store($this->task, $output))->toThrow(RuntimeException::class);
})->with(['not json' => ['no'], 'no list' => ['{"suggestions": "x"}'], 'wrong key' => ['{"ideas": []}']]);

it('keeps nothing for an empty week', function () {
    expect(app(ReviewTuningSuggestions::class)->store($this->task, '{"suggestions": []}'))->toHaveCount(0);
});

it('remembers which suggestion an answer undoes, only when that one was applied', function () {
    $applied = ReviewTuningSuggestion::factory()->applied()->create();
    $new = ReviewTuningSuggestion::factory()->create();

    $undo = app(ReviewTuningSuggestions::class)->store($this->task, suggestionJson(['reverts' => $applied->id, 'change' => ['values' => ['large_change_lines' => 1000]]]))->first();
    $other = app(ReviewTuningSuggestions::class)->store($this->task, suggestionJson(['reverts' => $new->id]))->first();

    expect($undo->reverts_suggestion_id)->toBe($applied->id)->and($other->reverts_suggestion_id)->toBeNull();
});

it('applies a global deep review suggestion to the saved settings, as the admin who answered', function () {
    $suggestion = ReviewTuningSuggestion::factory()->create(['kind' => 'tier', 'change' => ['values' => ['large_change_lines' => 1500]]]);

    $this->actingAs($this->admin)->post(route('pr-reviews.suggestions.apply', $suggestion))->assertRedirect();

    expect(app(DeepReviewSettings::class)->resolve(null)['large_change_lines'])->toBe(1500)
        ->and($suggestion->refresh()->state)->toBe('applied')
        ->and($suggestion->applied_by_user_id)->toBe($this->admin->id)
        ->and($suggestion->applied_at)->not->toBeNull()
        ->and($suggestion->baseline)->toHaveKeys(['downRate', 'votes', 'misses']);
});

it('applies a repository suggestion to that repository only', function () {
    $suggestion = ReviewTuningSuggestion::factory()->create(['scope' => 'acme/api', 'kind' => 'deep_review', 'change' => ['values' => ['specialists' => ['tests' => ['enabled' => false]]]]]);

    $this->actingAs($this->admin)->post(route('pr-reviews.suggestions.apply', $suggestion))->assertRedirect();

    expect($this->repository->refresh()->pr_review_deep_overrides)->toBe(['specialists' => ['tests' => ['enabled' => false]]])
        ->and(app(DeepReviewSettings::class)->saved())->toBe([]);
});

it('adds the patterns to the path filters of a repository that sets none in a file', function () {
    $suggestion = ReviewTuningSuggestion::factory()->pathExcludes()->create();

    $this->actingAs($this->admin)->post(route('pr-reviews.suggestions.apply', $suggestion))->assertRedirect();

    expect($this->repository->refresh()->pr_review_path_excludes)->toContain('clients/generated/**', 'vendor/**');
});

it('refuses to apply a suggestion that was answered', function () {
    $dismissed = ReviewTuningSuggestion::factory()->create(['state' => 'dismissed']);

    $this->actingAs($this->admin)->post(route('pr-reviews.suggestions.apply', $dismissed))->assertSessionHas('error');

    expect($dismissed->refresh()->state)->toBe('dismissed');
});

/** A suggestion that adds text after the first line of the review prompt. */
function promptSuggestion(string $added = ' Skip style nits.', string $scope = 'global'): ReviewTuningSuggestion
{
    $find = trim((string) strtok(app(PromptResolver::class)->fileContent('tasks-review'), "\n"));

    return ReviewTuningSuggestion::factory()->prompt()->create(['scope' => $scope, 'change' => ['prompt' => 'tasks-review', 'edits' => [['find' => $find, 'replace' => $find . $added]]]]);
}

it('applies a prompt suggestion in one step, as a new version of the prompt', function () {
    $suggestion = promptSuggestion();

    $this->actingAs($this->admin)->post(route('pr-reviews.suggestions.apply', $suggestion))->assertSessionHas('success');
    $this->post(route('pr-reviews.suggestions.apply', $suggestion))->assertSessionHas('error');

    $prompt = Prompt::query()->where('slug', 'tasks-review')->sole();
    expect($prompt->is_customized)->toBeTrue()
        ->and(substr_count((string) $prompt->content, 'Skip style nits.'))->toBe(1)
        ->and($prompt->versions()->count())->toBe(2)
        ->and($prompt->versions()->get()->last()->content)->toBe(app(PromptResolver::class)->fileContent('tasks-review'))
        ->and($suggestion->refresh()->state)->toBe('applied')
        ->and($suggestion->applied_by_user_id)->toBe($this->admin->id);
});

it('applies a suggestion for a prompt that was never saved and has no row', function () {
    Prompt::query()->where('slug', 'tasks-review')->delete();
    $suggestion = promptSuggestion();

    $this->actingAs($this->admin)->post(route('pr-reviews.suggestions.apply', $suggestion))->assertSessionHas('success');

    expect(Prompt::query()->where('slug', 'tasks-review')->sole()->content)->toContain('Skip style nits.')
        ->and($suggestion->refresh()->state)->toBe('applied');
});

it('leaves the prompt and the suggestion alone when the change does not fit, does not render or is for one repository', function (Closure $make, string $message) {
    $suggestion = $make();

    $this->actingAs($this->admin)->post(route('pr-reviews.suggestions.apply', $suggestion))->assertSessionHas('error', fn (string $error): bool => str_contains($error, $message));

    expect($suggestion->refresh()->state)->toBe('new')
        ->and(Prompt::query()->where('slug', 'tasks-review')->sole()->is_customized)->toBeFalse();
})->with([
    'text that is gone' => [fn () => ReviewTuningSuggestion::factory()->prompt()->create(['change' => ['prompt' => 'tasks-review', 'edits' => [['find' => 'text that is not there', 'replace' => 'x']]]]), 'does not fit'],
    'a code block' => [fn () => promptSuggestion(' @php echo 1; @endphp'), 'does not fit'],
    'an echo that runs code' => [fn () => promptSuggestion(" {{ config('app.key') }}"), 'does not fit'],
    'a condition that runs code' => [fn () => promptSuggestion(" @if(config('app.key')) x @endif"), 'does not fit'],
    'a PHP tag' => [fn () => promptSuggestion(' <?php echo 1; ?>'), 'does not fit'],
    'one repository' => [fn () => promptSuggestion(scope: 'acme/api'), 'one repository'],
]);

it('applies all prompt suggestions the page showed, and leaves what does not fit', function () {
    Queue::fake();
    $global = promptSuggestion();
    $second = promptSuggestion(' Second rule.');
    $forRepository = promptSuggestion(scope: 'acme/api');
    $stale = ReviewTuningSuggestion::factory()->prompt()->create(['change' => ['prompt' => 'tasks-review', 'edits' => [['find' => 'text that is not there', 'replace' => 'x']]]]);
    $tier = ReviewTuningSuggestion::factory()->create();
    $notShown = promptSuggestion(' Not shown.');

    $this->actingAs($this->admin)
        ->post(route('pr-reviews.suggestions.apply-prompts'), ['ids' => [$global->id, $second->id, $forRepository->id, $stale->id, $tier->id]])
        ->assertSessionHas('error', 'Applied 2 prompt changes. Changing 1 rule through pull requests. 1 could not be applied and is still open.');

    expect(Prompt::query()->where('slug', 'tasks-review')->sole()->content)->toContain('Skip style nits.', 'Second rule.')->not->toContain('Not shown.')
        ->and($global->refresh()->state)->toBe('applied')
        ->and($second->refresh()->state)->toBe('applied')
        ->and($stale->refresh()->state)->toBe('new')
        ->and($tier->refresh()->state)->toBe('new')
        ->and($notShown->refresh()->state)->toBe('new');
    Queue::assertPushed(OpenReviewRulePullRequestJob::class, fn ($job): bool => $job->suggestionId === $forRepository->id);
});

it('turns the text a repository suggestion adds into one rule', function (string $find, string $replace, ?string $rule) {
    $suggestion = ReviewTuningSuggestion::factory()->prompt()->create(['scope' => 'acme/api', 'title' => 'Skip nits', 'change' => ['prompt' => 'tasks-review', 'edits' => [['find' => $find, 'replace' => $replace]]]]);

    expect(app(ReviewTuningSuggestions::class)->repositoryRule($suggestion))->toBe($rule);
})->with([
    'a list item' => ['    - Old nit.', "    - Old nit.\n    - A nit that\n      costs nothing.", '- **Skip nits.** A nit that costs nothing.'],
    'words inside a sentence' => ['(do not raise them again):**', '(do not raise them again; the same cause is a repeat):**', '- **Skip nits.** The same cause is a repeat'],
    'text before a sentence that starts with the same word' => ['Skip tests.', 'Skip style nits. Skip tests.', '- **Skip nits.** Skip style nits.'],
    'text with bold at its ends' => ['Be thorough.', "Be thorough.\n- **Never** report style **nits**", '- **Skip nits.** **Never** report style **nits**'],
    'text that is replaced' => ['Be thorough.', 'Report only defects.', '- **Skip nits.** Report only defects.'],
    'text that is only removed' => ['Be thorough. Nitpick.', '', null],
    'a prompt variable' => ['Be thorough.', 'Be thorough. Read {{ $prBody }}.', null],
]);

it('dismisses a suggestion and changes nothing else', function () {
    $suggestion = ReviewTuningSuggestion::factory()->create();

    $this->actingAs($this->admin)->post(route('pr-reviews.suggestions.dismiss', $suggestion))->assertRedirect();

    expect($suggestion->refresh()->state)->toBe('dismissed')
        ->and($suggestion->dismissed_by_user_id)->toBe($this->admin->id)
        ->and(app(DeepReviewSettings::class)->saved())->toBe([]);
});

it('lets only an admin apply, dismiss or open a pull request', function () {
    $suggestion = ReviewTuningSuggestion::factory()->create();

    $this->actingAs($this->member)->post(route('pr-reviews.suggestions.apply', $suggestion))->assertForbidden();
    $this->post(route('pr-reviews.suggestions.dismiss', $suggestion))->assertForbidden();
    $this->post(route('pr-reviews.suggestions.open-pull-request', $suggestion))->assertForbidden();
    $this->post(route('pr-reviews.suggestions.apply-prompts'), ['ids' => [$suggestion->id]])->assertForbidden();

    expect($suggestion->refresh()->state)->toBe('new')->and(app(DeepReviewSettings::class)->saved())->toBe([]);
});

it('marks the suggestion it undoes as reverted when an undo is applied', function () {
    $original = ReviewTuningSuggestion::factory()->applied()->create();
    $undo = ReviewTuningSuggestion::factory()->create(['change' => ['values' => ['large_change_lines' => 1000]], 'reverts_suggestion_id' => $original->id]);

    $this->actingAs($this->admin)->post(route('pr-reviews.suggestions.apply', $undo))->assertRedirect();

    expect($original->refresh()->state)->toBe('reverted')->and($original->reverted_at)->not->toBeNull();
});

it('opens the prompt editor with the suggested change made, and saving it applies the suggestion', function () {
    $source = app(PromptResolver::class)->fileContent('tasks-review');
    $find = trim(strtok($source, "\n"));
    $suggestion = ReviewTuningSuggestion::factory()->prompt()->create(['change' => ['prompt' => 'tasks-review', 'edits' => [['find' => $find, 'replace' => "{$find} Skip style nits."]]]]);
    Prompt::query()->firstOrCreate(['slug' => 'tasks-review'], ['content' => null, 'is_customized' => false]);

    $this->actingAs($this->admin)->get(route('prompts.show', ['slug' => 'tasks-review', 'suggestion' => $suggestion->id]))->assertInertia(fn (Assert $page) => $page
        ->where('suggestion.id', $suggestion->id)
        ->where('suggestion.content', fn (string $content) => str_contains($content, "{$find} Skip style nits.")));

    $this->get(route('prompts.show', ['slug' => 'tasks-review']))->assertInertia(fn (Assert $page) => $page->where('suggestion', null));
    expect($suggestion->refresh()->state)->toBe('new');

    $content = str_replace($find, "{$find} Skip style nits.", $source);
    $this->put(route('prompts.update', 'tasks-review'), ['content' => $content, 'suggestion' => $suggestion->id])->assertRedirect();

    expect($suggestion->refresh()->state)->toBe('applied')->and($suggestion->applied_by_user_id)->toBe($this->admin->id);
});

it('does not open a prompt suggestion for a member or for another prompt', function () {
    $suggestion = ReviewTuningSuggestion::factory()->prompt()->create();

    $this->actingAs($this->member)->get(route('prompts.show', ['slug' => 'tasks-review', 'suggestion' => $suggestion->id]))->assertInertia(fn (Assert $page) => $page->where('suggestion', null));
    $this->actingAs($this->admin)->get(route('prompts.show', ['slug' => 'tasks-review-deep', 'suggestion' => $suggestion->id]))->assertInertia(fn (Assert $page) => $page->where('suggestion', null));
});

it('does not open the editor with an edit that adds code, or put code together from two edits', function (array $edits) {
    $prompt = Prompt::query()->where('slug', 'tasks-review')->sole();
    $prompt->update(['content' => 'Be thorough. Read {{ $prTitle }}. Braces: { a }.', 'is_customized' => true]);
    $suggestion = ReviewTuningSuggestion::factory()->prompt()->create(['change' => ['prompt' => 'tasks-review', 'edits' => $edits]]);

    $this->actingAs($this->admin)->get(route('prompts.show', ['slug' => 'tasks-review', 'suggestion' => $suggestion->id]))
        ->assertInertia(fn (Assert $page) => $page->where('suggestion.content', null));
})->with([
    'an echo' => [[['find' => 'Be thorough.', 'replace' => "{!! config('app.key') !!}"]]],
    'a changed echo' => [[['find' => '$prTitle', 'replace' => "config('app.key')"]]],
    'two edits' => [[['find' => 'Braces: { a', 'replace' => 'Braces: {{ a()'], ['find' => 'a() }.', 'replace' => 'a() }}.']]],
]);

it('makes no repository rule for a prompt that does not read the repository file', function () {
    $suggestion = ReviewTuningSuggestion::factory()->prompt('agents-review-feedback-triage')->create(['scope' => 'acme/api']);

    expect(app(ReviewTuningSuggestions::class)->repositoryRule($suggestion))->toBeNull();
});

it('says when a prompt edit no longer finds its text', function () {
    $suggestion = ReviewTuningSuggestion::factory()->prompt()->create(['change' => ['prompt' => 'tasks-review', 'edits' => [['find' => 'text that is not there', 'replace' => 'x']]]]);

    expect(app(ReviewTuningSuggestions::class)->proposedPrompt($suggestion))->toBeNull();
});

it('sends only an admin the suggestions on the PR reviews page', function () {
    PrReview::factory()->create();
    ReviewTuningSuggestion::factory()->create(['title' => 'Raise the threshold', 'evidence' => ['finding:1']]);
    ReviewTuningSuggestion::factory()->applied($this->admin->id, now()->subWeeks(6))->create(['title' => 'Older change']);

    $this->actingAs($this->member)->get(route('pr-reviews', ['tab' => 'suggestions']))->assertInertia(fn (Assert $page) => $page->where('tuning', null)->where('filters.tab', 'all'));
    $this->actingAs($this->admin)->get(route('pr-reviews', ['tab' => 'suggestions']))->assertInertia(fn (Assert $page) => $page
        ->where('filters.tab', 'suggestions')
        ->where('tuning.suggestions.0.title', 'Raise the threshold')
        ->where('tuning.suggestions.0.diff.0', ['label' => 'Large change threshold', 'before' => (string) config('yak.pr_review.deep.large_change_lines'), 'after' => '1500'])
        ->where('tuning.applied.0.title', 'Older change')
        ->where('tuning.applied.0.appliedBy', $this->admin->name));
});

it('measures an applied suggestion four weeks before and after, and waits for the four weeks', function () {
    $this->freezeTime();
    $now = CarbonImmutable::now();
    $suggestion = ReviewTuningSuggestion::factory()->applied(null, $now->subWeeks(5))->create(['scope' => 'acme/api']);
    $review = PrReview::factory()->create(['repo' => 'acme/api']);
    $make = fn (CarbonImmutable $at) => PrReviewFinding::factory()->create(['pr_review_id' => $review->id, 'repo' => 'acme/api', 'created_at' => $at]);
    // Before: three thumbs down and one up, one miss. After: one down and three up, no miss.
    foreach (['down', 'down', 'down', 'up'] as $value) {
        PrReviewRating::factory()->create(['pr_review_finding_id' => $make($now->subWeeks(7))->id, 'value' => $value]);
    }
    foreach (['down', 'up', 'up', 'up'] as $value) {
        PrReviewRating::factory()->create(['pr_review_finding_id' => $make($now->subWeeks(2))->id, 'value' => $value]);
    }
    PrReview::factory()->create(['repo' => 'acme/api', 'pr_number' => 5, 'pr_url' => 'https://github.com/acme/api/pull/5', 'submitted_at' => $now->subWeeks(8)->subDay()]);
    PrTeammateReviewThread::factory()->create(['repo' => 'acme/api', 'pr_number' => 5, 'pr_url' => 'https://github.com/acme/api/pull/5', 'review_state' => 'changes_requested', 'file_path' => 'app/A.php', 'line_number' => 3, 'commented_at' => $now->subWeeks(8)]);
    $metrics = app(ReviewTuningMetrics::class);

    $outcome = $metrics->outcomeOf($suggestion, ['acme/api'], $now);

    expect($outcome['before'])->toBe(['downRate' => 75.0, 'votes' => 4, 'misses' => 1])
        ->and($outcome['after'])->toBe(['downRate' => 25.0, 'votes' => 4, 'misses' => 0])
        ->and($outcome['verdict'])->toBe('helping')
        ->and($metrics->outcomeOf($suggestion, ['acme/api'], $now->subWeeks(2))['verdict'])->toBe('measuring');
});

it('marks an applied suggestion worse when the thumbs down rate rose and nothing got better', function () {
    $this->freezeTime();
    $now = CarbonImmutable::now();
    $suggestion = ReviewTuningSuggestion::factory()->applied(null, $now->subWeeks(5))->create(['scope' => 'acme/api', 'baseline' => ['downRate' => 10.0, 'votes' => 10, 'misses' => 0]]);
    $review = PrReview::factory()->create(['repo' => 'acme/api']);
    foreach (['down', 'down', 'up'] as $value) {
        PrReviewRating::factory()->create(['pr_review_finding_id' => PrReviewFinding::factory()->create(['pr_review_id' => $review->id, 'repo' => 'acme/api', 'created_at' => $now->subWeeks(2)])->id, 'value' => $value]);
    }

    expect(app(ReviewTuningMetrics::class)->outcomeOf($suggestion, ['acme/api'], $now)['verdict'])->toBe('worse');
});

it('does not measure a suggestion that was not applied', function () {
    expect(app(ReviewTuningMetrics::class)->outcomeOf(ReviewTuningSuggestion::factory()->create(), ['acme/api']))->toBeNull();
});
