<?php

use App\Http\Resources\ThreadRunLogData;
use App\Models\Automation;
use App\Models\Connection;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadDiff;
use App\Models\User;
use App\Services\Threads\ThreadList;
use Database\Seeders\RedesignDemoSeeder;
use Inertia\Testing\AssertableInertia;

function demoStack(): Thread
{
    return Thread::query()->withoutGlobalScopes()->where('name', 'add-team-invites')->firstOrFail();
}

test('the demo seeder runs twice and the thread page opens for every team mate', function () {
    $this->seed(RedesignDemoSeeder::class);
    $threadCount = Thread::query()->withoutGlobalScopes()->count();
    $this->seed(RedesignDemoSeeder::class);

    expect(Thread::query()->withoutGlobalScopes()->where('name', 'add-team-invites')->count())->toBe(1)
        ->and(Thread::query()->withoutGlobalScopes()->count())->toBe($threadCount);

    foreach (['jane.cooper@example.com', 'priya.shah@example.com', 'sam.lee@example.com'] as $email) {
        $this->actingAs(User::query()->where('email', $email)->firstOrFail())
            ->get(route('threads.show', demoStack()))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('Threads/Show')->where('thread.title', 'Add team invites'));
    }
});

test('everybody of the demo team sees the demo repositories and threads, also days later', function () {
    askGitHubWhoOpensRepositories();
    $this->seed(RedesignDemoSeeder::class);
    $this->travel(3)->days();

    foreach (['jane.cooper@example.com', 'priya.shah@example.com', 'sam.lee@example.com'] as $email) {
        $person = User::query()->where('email', $email)->firstOrFail();

        expect($this->actingAs($person)->get('/repos')->inertiaProps('repositories'))->toHaveCount(4);
        $this->actingAs($person)->get(route('threads.show', demoStack()))->assertOk();
    }
});

test('the demo seeder refuses to run in production', function () {
    $this->app->detectEnvironment(fn (): string => 'production');

    expect(fn () => app(RedesignDemoSeeder::class)->run())->toThrow(RuntimeException::class);
});

test('the main thread shows four parts in four repositories, each with its pull request facts', function () {
    $this->seed(RedesignDemoSeeder::class);

    $this->actingAs(User::query()->where('email', 'jane.cooper@example.com')->firstOrFail())
        ->get(route('threads.show', demoStack()))
        ->assertInertia(fn (AssertableInertia $page) => $page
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

test('the demo thread that closed with its merge stands under Done today', function () {
    $this->seed(RedesignDemoSeeder::class);

    $list = ThreadList::for(User::query()->where('email', 'jane.cooper@example.com')->firstOrFail(), withSidebarExtras: true);

    expect(array_column($list['merged'], 'title'))->toContain('Speed up the invoice export');
});

test('the demo has a connection in every state and automations with a found value', function () {
    $this->seed(RedesignDemoSeeder::class);
    $jane = User::query()->where('email', 'jane.cooper@example.com')->firstOrFail();

    $this->actingAs($jane)->get(route('connections.index'))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('connections', fn ($connections): bool => collect($connections)->pluck('status')->unique()->sort()->values()->all() === ['broken', 'needs_sign_in', 'off', 'works']));

    expect(Connection::query()->count())->toBeGreaterThanOrEqual(6)
        ->and(Automation::query()->whereHas('runs', fn ($runs) => $runs->whereNotNull('headline')->whereNotNull('thread_id'))->count())->toBe(3);
});

test('the demo says the same number of files everywhere, pushes only to a repository and knows where each turn begins', function () {
    $this->seed(RedesignDemoSeeder::class);
    $parts = Thread::query()->withoutGlobalScopes()->where('root_thread_id', demoStack()->id)->get();

    expect($parts)->toHaveCount(4)
        ->and(TaskRun::query()->where('repo', Repository::WORKSPACE_SLUG)->whereNotNull('commits')->count())->toBe(0);

    foreach ($parts as $part) {
        $diff = ThreadDiff::query()->where('thread_id', $part->id)->firstOrFail();

        expect($diff->files()->count())->toBe($diff->files_count)->toBe($part->primaryRepository?->changed_files)
            ->and(ThreadRunLogData::runs($part))->not->toBe([]);
    }
});

test('no setup bar shows for the demo people', function () {
    $this->seed(RedesignDemoSeeder::class);

    foreach (['jane.cooper@example.com', 'priya.shah@example.com', 'sam.lee@example.com'] as $email) {
        $this->actingAs(User::query()->where('email', $email)->firstOrFail())
            ->get(route('threads.show', demoStack()))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('setup.hasOwnAccount', true)->where('setup.hasDevice', true)->where('setup.needsYakAccount', false)->where('setup.brokenAccount', null));
    }
});

it('shows an idea in every state on the Ideas page, also just after midnight', function (): void {
    $this->travelTo('2026-03-02 00:10:00');
    $this->withoutVite();
    $this->seed(RedesignDemoSeeder::class);
    // The seeder ends with the real clock.
    $this->travelTo('2026-03-02 00:10:00');
    $jane = User::query()->where('email', 'jane.cooper@example.com')->firstOrFail();
    $page = $this->actingAs($jane)->get(route('ideas'))->assertOk()->viewData('page')['props'];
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
