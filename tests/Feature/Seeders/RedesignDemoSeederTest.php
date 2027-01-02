<?php

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Resources\SetupData;
use App\Http\Resources\ThreadRunLogData;
use App\Models\Automation;
use App\Models\Connection;
use App\Models\PrReviewRating;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadDiff;
use App\Models\User;
use App\Services\Threads\ThreadEventWindow;
use App\Services\Threads\ThreadList;
use Database\Seeders\RedesignDemoSeeder;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use Tests\Support\InMemoryThreadEventWindow;

/*
 * Seeding the demo is by far the dearest step here, so each test seeds once and checks everything that one seed shows.
 * Opening every thread page takes more than one test may use, so sixteen tests share them.
 */
beforeEach(function (): void {
    Storage::fake('artifacts');
    // Without this every stored event waits for Redis, which makes the seed several times dearer where there is none.
    app()->instance(ThreadEventWindow::class, new InMemoryThreadEventWindow);
    $this->withoutVite();
});

/** The seeder ends with the real clock, so the test stops time again after it. */
function seedRedesignDemo(string $at = TEST_NOW): void
{
    freezeTestClock(new DateTimeImmutable($at));
    app(RedesignDemoSeeder::class)->run();
    freezeTestClock(new DateTimeImmutable($at));
}

function demoPerson(string $email = 'jane.cooper@example.com'): User
{
    return User::query()->where('email', $email)->firstOrFail();
}

function demoThread(string $column, string $value): Thread
{
    return Thread::query()->withoutGlobalScopes()->where($column, $value)->firstOrFail();
}

it('refuses to seed the demo in production', function () {
    $this->app->detectEnvironment(fn (): string => 'production');

    expect(fn () => app(RedesignDemoSeeder::class)->run())->toThrow(RuntimeException::class);
});

it('shows the four parts of the main thread on its page', function () {
    seedRedesignDemo();
    $stack = demoThread('name', 'add-team-invites');

    $this->actingAs(demoPerson())->get(route('threads.show', $stack))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Threads/Show')
            ->where('thread.title', 'Add team invites')
            ->where('board', function ($board): bool {
                $rows = collect($board['rows']);

                return $rows->pluck('name')->all() === ['App', 'Mobile', 'Website', 'Docs']
                    && $rows->pluck('pullRequest.number')->all() === [128, 41, 77, 19]
                    && $rows->pluck('state')->all() === ['checks', 'failed', 'needs_you', 'checks']
                    && $rows[0]['pullRequest']['additions'] === 142
                    && $rows[2]['question']['text'] === 'Should the pricing page say that invites are free on every plan?';
            })
            ->has('checklist', 3)
            ->where('request.source.key', 'email')
            ->where('closedInfo', null));
});

it('shows every team mate the demo repositories and the main thread, also days later, without a setup bar', function (string $email) {
    askGitHubWhoOpensRepositories();
    seedRedesignDemo();
    $stack = demoThread('name', 'add-team-invites');
    $this->travel(3)->days();

    $person = demoPerson($email);
    $setup = SetupData::for($person);

    expect($setup)->hasOwnAccount->toBeTrue()->hasDevice->toBeTrue()->needsYakAccount->toBeFalse()->brokenAccount->toBeNull();
    $this->actingAs($person);
    expect($this->get('/repos')->inertiaProps('repositories'))->toHaveCount(4);
    $this->get(route('threads.show', $stack))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->component('Threads/Show')->where('thread.title', 'Add team invites'));
})->with(['jane.cooper@example.com', 'priya.shah@example.com', 'sam.lee@example.com']);

it('seeds twice without doubling anything, with files, connections and automations that agree', function () {
    seedRedesignDemo();
    $counts = fn (): array => [Thread::query()->withoutGlobalScopes()->count(), Repository::query()->count(), Connection::query()->count(), PrReviewRating::query()->count()];
    $before = $counts();
    seedRedesignDemo();

    expect($counts())->toBe($before)
        ->and(Thread::query()->withoutGlobalScopes()->where('name', 'add-team-invites')->count())->toBe(1)
        ->and(Connection::query()->count())->toBeGreaterThanOrEqual(6)
        ->and(Automation::query()->whereHas('runs', fn ($runs) => $runs->whereNotNull('headline')->whereNotNull('thread_id'))->count())->toBe(3)
        ->and(TaskRun::query()->where('repo', Repository::WORKSPACE_SLUG)->whereNotNull('commits')->count())->toBe(0);

    $parts = Thread::query()->withoutGlobalScopes()->where('root_thread_id', demoThread('name', 'add-team-invites')->id)->get();
    expect($parts)->toHaveCount(4);

    foreach ($parts as $part) {
        $diff = ThreadDiff::query()->where('thread_id', $part->id)->firstOrFail();

        expect($diff->files()->count())->toBe($diff->files_count)->toBe($part->primaryRepository?->changed_files)
            ->and(ThreadRunLogData::runs($part))->not->toBe([]);
    }

    expect(array_column(ThreadList::for(demoPerson(), withSidebarExtras: true)['merged'], 'title'))->toContain('Speed up the invoice export');

    $this->actingAs(demoPerson())->get(route('connections.index'))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('connections', fn ($connections): bool => collect($connections)->pluck('status')->unique()->sort()->values()->all() === ['broken', 'needs_sign_in', 'off', 'works']));

    $this->get(route('threads.show', demoThread('name', 'add-team-invites')))->assertOk();
});

it('opens the page of every demo thread', function (int $slice) {
    seedRedesignDemo();
    // What the browser sends when a person goes from one thread to the next: it has the sidebar, which costs more than the thread.
    $this->actingAs(demoPerson())->withHeaders([
        'X-Inertia' => 'true', 'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request()),
        'X-Inertia-Except-Once-Props' => 'threadList,nav', HandleInertiaRequests::KEEPS_SIDEBAR_HEADER => '1',
    ]);

    foreach (Thread::query()->withoutGlobalScopes()->whereNull('parent_thread_id')->orderBy('id')->get()->nth(16, $slice) as $thread) {
        $this->get(route('threads.show', $thread))->assertOk();
    }
})->with(range(0, 15));

it('shows an idea in every state on the Ideas page, also just after midnight', function () {
    seedRedesignDemo('2026-03-02 00:10:00');
    $page = $this->actingAs(demoPerson())->get(route('ideas'))->assertOk()->viewData('page')['props'];
    $ideas = collect($page['ideas']['data']);

    expect(array_column($page['awake'], 'title'))->toBe(['Offline maps'])
        ->and($page['awake'][0]['rest']['until'])->toBe('2026-03-02')
        ->and($page['letGoCount'])->toBe(2)
        ->and($ideas->pluck('state')->unique()->values()->all())->toBe(['growing', 'resting'])
        ->and($ideas->firstWhere('isWorking', true)['title'])->toBe('Faster search')
        ->and($ideas->firstWhere('asks', 'Asks you')['title'])->toBe('Price by seat')
        ->and($ideas->firstWhere('ownerName', 'Priya Shah')['title'])->toBe('Bulk rename');
    $invoices = Thread::query()->withoutGlobalScopes()->where('public_id', $ideas->firstWhere('title', 'Dark invoices')['id'])->firstOrFail();
    $files = collect($this->get(route('threads.show', $invoices))->viewData('page')['props']['sharedFiles'])->keyBy('name');
    expect($files->keys()->all())->toBe(['dark-invoices.html', 'where-are-we.html', 'build.md'])
        ->and($files['dark-invoices.html']['versions'])->toHaveCount(2)
        ->and($files['where-are-we.html']['page']['parts']['open'])->toHaveCount(2);
    expect($this->get(route('shared-files.raw', ['publicId' => $files['dark-invoices.html']['id'], 'notes' => 1]))->assertOk()->streamedContent())->toContain('One invoice, two themes');
    $this->get($page['awake'][0]['coverUrl'])->assertOk()->assertHeader('Content-Type', 'image/png');
});
