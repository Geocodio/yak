<?php

use App\Http\Resources\PullRequestThreadHoldData;
use App\Http\Resources\ReviewTuningData;
use App\Http\Resources\ThreadReviewFindingsData;
use App\Http\Resources\ThreadReviewRangeData;
use App\Http\Resources\ThreadReviewsData;
use App\Models\PrReviewRating;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use App\Services\DeepReview\DeepReviewSettings;
use App\Services\Threads\ThreadReviews;
use Database\Seeders\RedesignDemoSeeder;

beforeEach(function (): void {
    config()->set('yak.channels.github.installation_id', 1);
    $this->seed(RedesignDemoSeeder::class);
    $this->jane = User::query()->where('email', 'jane.cooper@example.com')->firstOrFail();
});

/** @return array{pullRequests: list<array<string, mixed>>, events: list<array<string, mixed>>, address?: array<string, mixed>} */
function demoReviewsOf(string $title): array
{
    $thread = Thread::query()->withoutGlobalScopes()->where('title', $title)->firstOrFail();

    return ThreadReviewsData::for($thread, User::query()->where('email', 'jane.cooper@example.com')->firstOrFail());
}

/** @return array<string, mixed> */
function demoPullRequestOf(string $title, int $number = 0): array
{
    $pullRequests = demoReviewsOf($title)['pullRequests'];

    return $number === 0 ? $pullRequests[0] : collect($pullRequests)->firstWhere('pullRequest.number', $number);
}

it('seeds twice without doubling anything and refuses in production', function (): void {
    $counts = fn (): array => [Thread::query()->withoutGlobalScopes()->count(), PrReviewRating::query()->count(), Repository::query()->count()];
    $before = $counts();
    $this->seed(RedesignDemoSeeder::class);

    expect($counts())->toBe($before);

    $this->app->detectEnvironment(fn (): string => 'production');

    expect(fn () => app(RedesignDemoSeeder::class)->run())->toThrow(RuntimeException::class);
});

it('enables PR review on every demo repository', function (): void {
    expect(Repository::query()->where('slug', '!=', Repository::WORKSPACE_SLUG)->where('pr_review_enabled', false)->count())->toBe(0);
});

it('shows each pull request of the main thread in its own review state', function (): void {
    $rows = collect(demoReviewsOf('Add team invites')['pullRequests'])->keyBy('pullRequest.number');

    expect($rows->map(fn (array $row): string => $row['state'])->all())->toBe([128 => 'deep_running', 41 => 'failed', 77 => 'reviewed', 19 => 'stale'])
        ->and($rows[128]['tier']['level'])->toBe('careful')
        ->and(collect($rows[128]['teammates'])->pluck('state', 'login')->all())->toBe(['priya-shah' => 'changes_requested', 'sam-lee' => 'requested'])
        ->and($rows[128]['deep'])->toMatchArray(['state' => 'running', 'done' => 2, 'total' => 5])
        ->and($rows[41]['failure']['kind'])->toBe('usage_limit')
        ->and($rows[41]['failure']['resetsAt'])->not->toBeNull()
        ->and($rows[77])->toMatchArray(['verdict' => 'Looks good', 'findings' => ['open' => 0, 'addressed' => 0, 'total' => 0, 'notPosted' => 0]])
        ->and($rows[77]['tier']['level'])->toBe('quick')
        ->and($rows[19]['isBehindHead'])->toBeTrue();
});

it('gives the careful pull request findings with proof, a proposed change and ratings', function (): void {
    $thread = Thread::query()->withoutGlobalScopes()->where('title', 'Add the invite endpoint and the invite dialog')->firstOrFail();
    $row = app(ThreadReviews::class)->rowFor($thread, 128);
    $details = collect(ThreadReviewFindingsData::for($row['pullRequest']['url'], app(ThreadReviews::class)->openFindings($row['pullRequest']['url']))['findings']);
    $proven = $details->firstWhere('proof', 'reproduced');

    expect($proven['proofRun']['command'])->not->toBeNull()
        ->and($proven['proofRun']['output'])->not->toBeNull()
        ->and($proven['change']['replacement'])->not->toBe([])
        ->and($details->whereNotNull('change'))->toHaveCount(2)
        ->and(PrReviewRating::query()->where('value', 'down')->whereNotNull('reason')->count())->toBeGreaterThanOrEqual(3)
        ->and(collect(ThreadReviewsData::for($thread, $this->jane)['events'])->flatMap(fn (array $event): array => $event['findings'])->pluck('rating.value')->filter()->count())->toBeGreaterThanOrEqual(1);
});

it('shows the commits after a stale review from the cache, without GitHub', function (): void {
    $thread = Thread::query()->withoutGlobalScopes()->where('title', 'Document team invites')->firstOrFail();
    $range = ThreadReviewRangeData::for($thread, app(ThreadReviews::class)->rowFor($thread, 19) ?? []);

    expect($range['state'])->toBe('ready')
        ->and($range['data']['commits'])->toHaveCount(2)
        ->and($range['data']['files'])->toHaveCount(2);
});

it('holds the deep review of one pull request for the usage limit', function (): void {
    $row = demoPullRequestOf('Add rate limits to the export API');

    expect($row['state'])->toBe('deep_held')
        ->and($row['deep'])->toMatchArray(['state' => 'held', 'percent' => 91])
        ->and($row['deep']['heldUntil'])->not->toBeNull();
});

it('addresses feedback in a thread: Yak handles seven of nine items, leaves a nit as it is and asks two decisions', function (): void {
    $reviews = demoReviewsOf('Export usage as CSV');
    $states = collect($reviews['tabs'][0]['items'])->countBy('state')->all();
    $steps = collect($reviews['address']['questions']['steps']);

    expect($reviews['address']['isAddressing'])->toBeTrue()
        ->and($reviews['tabs'][0]['items'])->toHaveCount(9)
        ->and($states)->toEqual(['decide' => 2, 'fixed' => 2, 'fixing' => 2, 'queued' => 1, 'left' => 1, 'withdrawn' => 1])
        ->and(collect($reviews['tabs'][0]['items'])->firstWhere('state', 'left')['reason'])->toStartWith('Left as is')
        ->and(collect($reviews['address']['plan']['items'])->firstWhere('authorLogin', 'priya-shah')['reply']['status'])->toBe('ready')
        ->and($steps)->toHaveCount(2)
        ->and($steps->every(fn (array $step): bool => $step['found'] !== null && $step['why'] !== null && $step['recommendation'] !== null))->toBeTrue();
});

it('is ready to merge on the pull request whose second round confirmed the fixes', function (): void {
    $tab = demoReviewsOf('Cache the pricing page')['tabs'][0];

    expect(collect($tab['items'])->pluck('state')->sort()->values()->all())->toBe(['confirmed', 'confirmed', 'withdrawn'])
        ->and($tab['checks']['state'])->toBe('passed')
        ->and(array_column($tab['rounds'], 'key'))->toBe(['r1', 'r2'])
        ->and($tab['commits'])->toHaveCount(2);
});

it('finishes round two with the fixes confirmed and the teammate approving', function (): void {
    $reviews = demoReviewsOf('Cache the pricing page');
    $row = $reviews['pullRequests'][0];

    expect($row)->toMatchArray(['state' => 'reviewed', 'round' => 2, 'verdict' => 'Looks good', 'scope' => 'incremental'])
        ->and($row['findings'])->toMatchArray(['open' => 0, 'addressed' => 3])
        ->and($row['teammates'][0]['state'])->toBe('approved')
        ->and($reviews['address']['plan']['isRunning'])->toBeFalse()
        ->and($reviews['address']['rounds'])->toHaveCount(1);
});

it('offers Apply on a quick review with findings to tick', function (): void {
    $reviews = demoReviewsOf('Fix typos in the importer docs');

    expect($reviews['pullRequests'][0]['tier']['level'])->toBe('quick')
        ->and($reviews['pullRequests'][0]['findings']['open'])->toBe(3)
        ->and($reviews['address']['quickApply'])->toHaveCount(1);
});

it('leaves one reviewed pull request that no thread holds', function (): void {
    expect(PullRequestThreadHoldData::for('acme/payments-api', 301, $this->jane))->toMatchArray(['isHeld' => false])
        ->and(PullRequestThreadHoldData::start('acme/payments-api#301'))->not->toBeNull();
});

it('has tuning suggestions, one of them applied with how it did before, and one repository override', function (): void {
    $tuning = ReviewTuningData::forAdmin();
    $acme = Repository::query()->where('slug', 'acme-app')->firstOrFail();

    expect($tuning['suggestions'])->toHaveCount(3)
        ->and(collect($tuning['suggestions'])->pluck('kind')->sort()->values()->all())->toBe(['deep_review', 'path_excludes', 'prompt'])
        ->and($tuning['applied'])->toHaveCount(1)
        ->and($tuning['applied'][0]['before'])->toMatchArray(['downRate' => 41.2, 'votes' => 17])
        ->and(app(DeepReviewSettings::class)->overridesOf($acme)['large_change_lines'])->toBe(600);

    $this->actingAs($this->jane)->get(route('pr-reviews', ['tab' => 'suggestions']))->assertOk();
    $this->actingAs($this->jane)->get(route('settings.pr-review'))->assertOk();
});

it('opens every demo thread page and the review pages', function (): void {
    $this->actingAs($this->jane);

    foreach (Thread::query()->withoutGlobalScopes()->whereNull('parent_thread_id')->get() as $thread) {
        $this->get(route('threads.show', $thread))->assertOk();
    }

    $this->get('/pr-reviews/for/acme/payments-api/301')->assertOk();
    $this->get('/pr-reviews/for/acme-app/134')->assertOk();
});
