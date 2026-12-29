<?php

use App\Enums\AutomationRunReason;
use App\Enums\AutomationRunState;
use App\Enums\ThreadVisibility;
use App\Http\Resources\Redesign\PullRequestLinkData;
use App\Models\Automation;
use App\Models\ClaudeAccount;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\User;
use App\Services\Automations\AutomationRunner;
use App\Services\Threads\ThreadRequestStatus;
use Tests\Support\WholeJobWorld;

require_once __DIR__ . '/../../Support/WholeJobWorld.php';
require_once __DIR__ . '/StoryHelpers.php';

beforeEach(function (): void {
    startStory($this);
    $this->priya = User::factory()->create(['name' => 'Priya Shah', 'email' => 'priya@acme.test']);
});
afterEach(function (): void {
    $this->world->clean();
    expect($this->world->jobErrors)->toBe([]);
});

/** A person starts a thread on the page. */
function startStoryThread(object $test, User $person, string $text, string $repository = 'acme/api', ?ClaudeAccount $account = null): void
{
    $test->actingAs($person)->post(route('threads.store'), ['repo' => $repository, 'mode' => 'fix', 'description' => $text, 'claude_account_id' => $account?->id])->assertSessionHasNoErrors();
}

function sayInStory(object $test, User $person, Thread $thread, string $text): void
{
    $test->actingAs($person)->post(route('threads.messages.store', $thread), ['message' => $text])->assertSessionHasNoErrors();
}

it('answers two people in one thread one after the other, each in their own name, in one pull request', function (): void {
    $world = $this->world;
    startStoryThread($this, $this->jane, 'Add the monthly report.');
    $world->settle();

    // Claude works for Jane when Priya writes, so her request waits for its own turn.
    sayInStory($this, $this->priya, mainThread(), 'Add a total row too.');
    $world->settle();
    $world->claude('main', commits('src/report.php'));
    $world->claude('main', commits('src/total.php'));
    $world->settle();
    $world->checks('acme/api', (string) mainThread()->branch, passed: true);
    $world->settle();

    $turns = TaskRun::query()->orderBy('id')->get();
    expect($turns->pluck('driver_user_id')->all())->toBe([$this->jane->id, $this->priya->id])
        ->and(textsSentTo($world, 'main')->get(0))->toContain('monthly report')->not->toContain('total row')
        ->and(textsSentTo($world, 'main')->get(1))->toContain('total row')->toContain('Priya')
        ->and($world->github->pulls)->toHaveCount(1)
        ->and($world->sandboxes->changedFiles('acme/api', 'main', (string) mainThread()->branch))->toBe(['src/report.php', 'src/total.php']);
});

it('keeps the waiting requests after a stop until a person goes on', function (): void {
    $world = $this->world;
    startStoryThread($this, $this->jane, 'Add the monthly report.');
    $world->settle();
    sayInStory($this, $this->priya, mainThread(), 'Add a total row too.');
    $world->settle();

    $this->actingAs($this->jane)->post(route('threads.stop', mainThread()))->assertSessionHasNoErrors();
    $world->claude('main', commits('src/total.php'));
    $world->settle();
    expect(ThreadRequestStatus::for(mainThread())['key'])->toBe('stopped')
        ->and(ThreadRequestStatus::scope(Thread::query(), ['stopped'])->count())->toBe(1);

    // Yak starts stopped work again only when a worker died, and here a person pressed Stop.
    $world->minutes(46);
    expect($world->turns)->toBe([])
        ->and($world->github->pulls)->toBe([])
        ->and(mainThread()->headTask()?->stop_summary)->toBe('Jane Cooper stopped this request.');

    $this->actingAs($this->priya)->post(route('threads.queue.resume', mainThread()))->assertSessionHasNoErrors();
    $world->settle();
    $world->checks('acme/api', (string) mainThread()->branch, passed: true);
    $world->settle();
    expect(textsSentTo($world, 'main'))->toHaveCount(1)
        ->and(textsSentTo($world, 'main')->first())->toContain('total row')
        ->and($world->github->pulls)->toHaveCount(1);
});

it('goes on after the process of Claude died in the middle of a turn, without a second pull request', function (): void {
    $world = $this->world;
    $world->claude('main', function (Thread $thread, string $text, WholeJobWorld $world): string {
        $world->sandboxes->commit($thread, 'src/report.php', 'Half of the report');

        return 'CRASH';
    });
    $world->claude('main', commits('src/report.php'));
    startStoryThread($this, $this->jane, 'Add the monthly report.');
    $world->settle();
    $world->minutes(6);

    if (count($world->turns) < 2) {
        $this->actingAs($this->jane)->post(route('threads.retry', mainThread()))->assertSessionHasNoErrors();
        $world->settle();
    }

    $world->checks('acme/api', (string) mainThread()->branch, passed: true);
    $world->settle();
    expect($world->turns)->toHaveCount(2)
        ->and($world->github->pulls)->toHaveCount(1)
        ->and($world->sandboxes->commitCount('acme/api', 'main..' . mainThread()->branch))->toBe(2);
});

it('keeps work that Claude does while a person merges the pull request', function (): void {
    $world = $this->world;
    $world->claude('main', commits('src/report.php'));
    startStoryThread($this, $this->jane, 'Add the monthly report.');
    $world->settle();
    $world->checks('acme/api', (string) mainThread()->branch, passed: true);
    $world->settle();
    $firstPullRequest = $world->github->pulls[0]['number'];

    sayInStory($this, $this->jane, mainThread(), 'Add a total row.');
    $world->claude('main', function (Thread $thread, string $text, WholeJobWorld $world) use ($firstPullRequest): string {
        $world->merge('acme/api', $firstPullRequest);
        $world->sandboxes->commit($thread, 'src/total.php', 'Add the total row');

        return 'Added the total row.';
    });
    $world->settle();
    $branch = (string) mainThread()->branch;
    $world->checks('acme/api', $branch, passed: true);
    $world->settle();

    $open = collect($world->github->pulls)->where('state', 'open');
    expect($open)->toHaveCount(1)
        ->and($world->sandboxes->changedFiles('acme/api', 'main', $open->first()['head']))->toBe(['src/total.php'])
        ->and(mainThread()->isOpen())->toBeTrue();
});

it('sends nothing of a private family to GitHub until its owner agrees once, then opens every pull request', function (): void {
    $world = $this->world;
    $personal = ClaudeAccount::factory()->create(['owner_user_id' => $this->jane->id]);
    $world->claude('main', function (Thread $thread, string $text, WholeJobWorld $world): string {
        $world->tool($thread, 'propose_plan', ['headline' => 'Monthly report', 'parts' => array_map(
            fn (string $name): array => ['key' => $name, 'name' => $name, 'title' => "Part {$name}", 'brief' => "Do {$name}.", 'repo' => "acme/{$name}", 'why' => 'It is needed.'], ['site', 'docs'],
        )]);

        return 'The plan is started.';
    });
    $world->claude('site', commits('page.html'));
    $world->claude('docs', commits('report.md'));
    array_map(fn () => $world->claude('main', fn (): string => 'Noted.'), range(1, 6));
    startStoryThread($this, $this->jane, 'Add the monthly report.', account: $personal);
    $this->actingAs($this->jane)->put(route('threads.share.update', mainThread()), ['mode' => 'only_me'])->assertSessionHasNoErrors();
    $world->settle();
    $world->minutes(20);

    expect(mainThread()->visibility)->toBe(ThreadVisibility::Private)
        ->and($world->github->pulls)->toBe([])
        ->and($world->sandboxes->branchHead('acme/site', (string) part('site')->branch))->toBeNull()
        ->and($world->sandboxes->branchHead('acme/docs', (string) part('docs')->branch))->toBeNull();

    $this->actingAs($this->priya)->post(route('threads.pull-request.store', mainThread()), ['acknowledged_private_publish' => true])->assertNotFound();
    $this->actingAs($this->jane)->post(route('threads.pull-request.store', mainThread()), ['acknowledged_private_publish' => true])->assertSessionHasNoErrors();
    $world->settle();
    $world->checks('acme/site', (string) part('site')->branch, passed: true);
    $world->checks('acme/docs', (string) part('docs')->branch, passed: true);
    $world->settle();

    expect(collect($world->github->pulls)->pluck('repo')->sort()->values()->all())->toBe(['acme/docs', 'acme/site'])
        ->and(PullRequestLinkData::forFamily(mainThread(), $this->jane))->toHaveCount(2);
});

it('takes a thread without a repository to a pull request in the repository that the work needs', function (): void {
    $world = $this->world;
    Repository::workspace();
    $world->claude('main', function (Thread $thread, string $text, WholeJobWorld $world): string {
        $answer = $world->tool($thread, 'add_repository', ['repo' => 'acme/docs', 'reason' => 'The report belongs there.']);
        expect($answer)->toContain('Added acme/docs');
        $world->sandboxes->commit($thread, 'docs/report.md', 'Describe the report', (string) $thread->repositories()->where('repo', 'acme/docs')->value('sandbox_path'));

        return 'Described the report.';
    });
    startStoryThread($this, $this->jane, 'Where do we describe the monthly report? Add it there.', Repository::WORKSPACE_SLUG);
    $world->settle();
    $row = mainThread()->repositories()->where('repo', 'acme/docs')->sole();
    $world->checks('acme/docs', (string) $row->branch, passed: true);
    $world->settle();

    expect($world->github->pulls)->toHaveCount(1)
        ->and($world->github->pulls[0]['repo'])->toBe('acme/docs')
        ->and($row->refresh()->pull_request_number)->toBe(101);

    $world->merge('acme/docs', 101);
    $world->settle();
    expect($row->refresh()->pull_request_state?->value ?? $row->pull_request_state)->toBe('merged');
});

it('runs an automation twice: the same problem goes on in the same thread and the same pull request', function (): void {
    $world = $this->world;
    $automation = Automation::factory()->active()->time()->create(['created_by_user_id' => $this->jane->id, 'repository' => 'acme/api', 'claude_account_id' => $this->account->id, 'name' => 'Weekly report']);
    $run = function (string $file, string $headline) use ($world, $automation) {
        $world->claude('main', function (Thread $thread, string $text, WholeJobWorld $world) use ($file, $headline): string {
            $world->sandboxes->commit($thread, $file, "Change {$file}");
            $world->tool($thread, 'finish_run', ['outcome' => 'result', 'headline' => $headline]);

            return $headline;
        });
        $started = app(AutomationRunner::class)->start($automation->refresh(), AutomationRunReason::Time);
        $world->settle();
        $world->checks('acme/api', (string) mainThread()->branch, passed: true);
        $world->settle();

        return $started->refresh();
    };

    $first = $run('src/report.php', 'One report was wrong.');
    $this->travel(1)->days();
    $second = $run('src/total.php', 'The total was wrong too.');

    expect([$first->state, $second->state])->toBe([AutomationRunState::Result, AutomationRunState::Result])
        ->and($second->thread_id)->toBe($first->thread_id)
        ->and($second->headline)->toBe('The total was wrong too.')
        ->and($world->github->pulls)->toHaveCount(1)
        ->and($world->sandboxes->changedFiles('acme/api', 'main', (string) mainThread()->branch))->toBe(['src/report.php', 'src/total.php']);
});

it('lets a person take over a part that failed, and the plan still ends with every pull request', function (): void {
    $world = $this->world;
    planByEmail($this, ['site' => 'acme/site', 'docs' => 'acme/docs']);
    array_map(fn () => $world->claude('main', fn (): string => 'Noted.'), range(1, 6));
    $world->claude('docs', commits('report.md'));
    array_map(fn () => $world->claude('site', fn (): string => 'API Error: 400 invalid_request_error'), range(1, 3));
    $world->settle();
    $world->minutes(5);

    $this->actingAs($this->priya)->post(route('threads.stack.take-over', part('site')))->assertSessionHasNoErrors();
    sayInStory($this, $this->priya, part('site'), 'Use the new colours.');
    $world->forget('site');
    $world->claude('site', commits('colours.css'));
    $world->settle();

    foreach (['site', 'docs'] as $name) {
        $world->checks("acme/{$name}", (string) part($name)->branch, passed: true);
        $world->settle();
        $world->merge("acme/{$name}", storyPullRequestOf($name));
        $world->settle();
    }

    $world->minutes(2);
    expect(textsSentTo($world, 'site')->last())->toContain('new colours')
        ->and(part('site')->takenOverBy?->is($this->priya))->toBeTrue()
        ->and(collect($world->github->pulls)->where('merged', true))->toHaveCount(2)
        ->and($world->sandboxes->changedFiles('acme/site', 'main~1', 'main'))->toBe(['colours.css'])
        ->and(mainThread()->isOpen())->toBeFalse();
});
