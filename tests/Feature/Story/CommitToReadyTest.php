<?php

use App\Enums\JointTestState;
use App\Enums\TaskStatus;
use App\Http\Resources\Redesign\ThreadBoardData;
use App\Mail\ThreadNoticeMail;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Services\Push\PushEvent;
use App\Services\Push\ThreadPush;
use App\Services\Stacks\StackListing;
use App\Services\Threads\PullRequests\OpenPullRequest;
use App\Services\Threads\ThreadFamilyWork;
use Illuminate\Support\Facades\Mail;
use Tests\Support\WholeJobWorld;

require_once __DIR__ . '/../../Support/WholeJobWorld.php';
require_once __DIR__ . '/StoryHelpers.php';

beforeEach(fn () => startStory($this));
afterEach(fn () => $this->world->clean());

it('lets every part wait for CI before its pull request opens, also in the repository of the main thread', function (): void {
    planByEmail($this, ['api' => 'acme/api', 'site' => 'acme/site']);
    $this->world->claude('api', commits('src/endpoint.php'));
    $this->world->claude('site', commits('page.html'));
    $this->world->settle();

    expect(part('site')->headTask()->status)->toBe(TaskStatus::AwaitingCi)
        ->and(part('api')->headTask()->status)->toBe(TaskStatus::AwaitingCi)
        ->and($this->world->github->pulls)->toBe([])
        ->and(mainThread()->all_ready_notified_at)->toBeNull();

    $this->world->checks('acme/api', (string) part('api')->branch, passed: true);
    $this->world->settle();

    expect($this->world->github->pulls)->toHaveCount(1)->and(mainThread()->all_ready_notified_at)->toBeNull();
});

it('does not call a new commit of a sub-thread green before its CI ran', function (): void {
    planByEmail($this, ['site' => 'acme/site', 'docs' => 'acme/docs']);
    $this->world->claude('site', commits('page.html'));
    $this->world->claude('docs', commits('report.md'));
    $this->world->claude('main', fn (): string => 'Both parts reported.');
    $this->world->settle();
    $this->world->checks('acme/site', (string) part('site')->branch, passed: true);
    $this->world->checks('acme/docs', (string) part('docs')->branch, passed: true);
    $this->world->settle();
    expect(mainThread()->all_ready_notified_at)->not->toBeNull();

    $this->world->claude('site', commits('page.html'));
    $this->world->claude('main', fn (): string => 'Site changed.');
    $this->travel(5)->minutes();
    $this->actingAs($this->jane)->post(route('threads.messages.store', part('site')), ['message' => 'Make the title bigger.'])->assertSessionHasNoErrors();
    $this->world->settle();

    expect(part('site')->primaryRepository)->ci_status->toBe('running')->ci_checks->toBeNull()
        ->and(mainThread()->all_ready_notified_at)->toBeNull();

    $this->world->checks('acme/site', (string) part('site')->branch, passed: true);
    $this->world->settle();

    expect(mainThread()->all_ready_notified_at)->not->toBeNull();
});

it('gives a commit without any check its answer after the CI timeout', function (): void {
    planByEmail($this, ['site' => 'acme/site', 'docs' => 'acme/docs']);
    $this->world->claude('site', commits('page.html'));
    $this->world->claude('docs', commits('report.md'));
    $this->world->claude('main', fn (): string => 'Both parts reported.');
    $this->world->settle();
    $this->world->checks('acme/site', (string) part('site')->branch, passed: true);
    $this->world->checks('acme/docs', (string) part('docs')->branch, passed: true);
    $this->world->settle();
    $this->world->claude('docs', commits('report.md'));
    $this->world->claude('main', fn (): string => 'Docs changed.');
    $this->actingAs($this->jane)->post(route('threads.messages.store', part('docs')), ['message' => 'Add an example.'])->assertSessionHasNoErrors();
    $this->world->settle();
    $this->world->github->withoutChecks[] = (string) $this->world->sandboxes->branchHead('acme/docs', (string) part('docs')->branch);

    expect(mainThread()->all_ready_notified_at)->toBeNull();

    $this->world->minutes(46);

    expect(part('docs')->primaryRepository->ci_status)->toBe('passing')->and(mainThread()->all_ready_notified_at)->not->toBeNull();
});

it('takes the CI fix of a part as a new commit that CI checks before the pull request opens', function (): void {
    planByEmail($this, ['site' => 'acme/site', 'docs' => 'acme/docs']);
    $this->world->claude('docs', commits('report.md'));
    $this->world->claude('site', commits('page.html'));
    array_map(fn () => $this->world->claude('main', fn (): string => 'Noted.'), range(1, 5));
    $this->world->settle();
    $branch = (string) part('site')->branch;
    $commitCount = $this->world->sandboxes->commitCount('acme/site', "main..{$branch}");
    $this->world->claude('site', commits('page.html'));
    $this->world->checks('acme/site', $branch, passed: false);
    $this->world->settle();

    expect(part('site')->headTask())->status->toBe(TaskStatus::AwaitingCi)->error_log->toBeNull()
        ->and($this->world->sandboxes->commitCount('acme/site', "main..{$branch}"))->toBe($commitCount + 1)
        ->and($this->world->github->pulls)->toBe([]);

    $this->world->checks('acme/site', $branch, passed: true);
    $this->world->settle();

    expect(part('site')->headTask()->status)->toBe(TaskStatus::Success)->and($this->world->github->pulls)->toHaveCount(1);
});

it('waits for the API inside the turn of a sub-thread, starts it again when the API stays away, and never reports it as a result', function (): void {
    planByEmail($this, ['site' => 'acme/site', 'docs' => 'acme/docs']);
    $this->world->claude('docs', commits('report.md'));
    array_map(fn () => $this->world->claude('site', fn (): string => 'API Error: 529 overloaded_error'), range(1, 4));
    $this->world->settle();

    foreach ([5, 10, 20] as $minutes) {
        expect(part('site')->runs()->count())->toBe(1)
            // The board offers Stop for the state `working` only.
            ->and(collect(ThreadBoardData::for(mainThread(), $this->jane)['rows'])->firstWhere('stateText', 'Waits for Claude')['state'] ?? null)->toBe('working');
        $this->world->minutes($minutes);
        $this->world->settle();
    }

    expect(storyReportsOf('site'))->toBeEmpty()->and(part('site')->runs()->count())->toBe(2);

    $this->world->claude('site', commits('page.html'));
    $this->world->claude('main', fn (): string => 'Noted.');
    $this->world->settle();

    expect(storyReportsOf('site'))->toHaveCount(1)->and(storyReportsOf('site')[0])->toStartWith('result: Changed page.html.');
});

it('keeps the branch and the commits of a part that failed for good, and waits for a person', function (array $files): void {
    planByEmail($this, ['api' => 'acme/api', 'docs' => 'acme/docs']);
    $this->world->claude('docs', commits('report.md'));
    array_map(fn () => $this->world->claude('main', fn (): string => 'Noted.'), range(1, 6));
    $this->world->claude('api', function (Thread $thread, string $text, WholeJobWorld $world) use ($files): string {
        foreach ($files as $file) {
            $world->sandboxes->commit($thread, $file, 'Add the endpoint');
        }

        return 'CRASH';
    });
    array_map(fn () => $this->world->claude('api', fn (): string => 'CRASH'), range(1, 11));
    $this->world->settle();
    $this->world->minutes(3);
    $branch = (string) part('api')->branch;
    $runCount = part('api')->runs()->count();

    expect(storyReportsOf('api')->last())->toStartWith('failure: ')->and(StackListing::state(part('api')))->toBe('failed');

    // The sweep that starts stopped tasks again runs every fifteen minutes.
    $this->world->claude('api', commits('src/other.php'));
    $this->world->minutes(20);

    expect(part('api'))->branch->toBe($branch)
        ->and(part('api')->runs()->count())->toBe($runCount)
        ->and($files === [] ? [] : $this->world->sandboxes->changedFiles('acme/api', 'main', $branch))->toBe($files);
})->with([
    'with a commit' => [['src/endpoint.php']],
    'before its first commit' => [[]],
]);

it('lets a person start a part again after Yak tried twice, up to its pull request', function (): void {
    planByEmail($this, ['site' => 'acme/site', 'docs' => 'acme/docs']);
    $this->world->claude('docs', commits('report.md'));
    array_map(fn () => $this->world->claude('main', fn (): string => 'Noted.'), range(1, 3));
    array_map(fn () => $this->world->claude('site', fn (): string => 'CRASH'), range(1, 30));
    $this->world->settle();
    $this->world->minutes(30);
    $this->world->forget('site');
    $this->world->claude('site', commits('page.html'));
    $this->actingAs($this->jane)->post(route('threads.rerun', part('site')))->assertSessionHasNoErrors();
    $this->world->settle();
    $this->world->checks('acme/site', (string) part('site')->branch, passed: true);
    $this->world->settle();

    expect(part('site')->primaryRepository->pull_request_number)->not->toBeNull();
});

it('tells the main thread once when CI of a part stays red until Yak gives up', function (): void {
    $push = Mockery::spy(ThreadPush::class)->shouldIgnoreMissing(0);
    app()->instance(ThreadPush::class, $push);
    planByEmail($this, ['site' => 'acme/site', 'docs' => 'acme/docs']);
    $this->world->claude('docs', commits('report.md'));
    $this->world->claude('site', commits('page.html'));
    array_map(fn () => $this->world->claude('main', fn (): string => 'Noted.'), range(1, 5));
    $this->world->settle();
    $this->world->checks('acme/docs', (string) part('docs')->branch, passed: true);

    for ($red = 0; $red < 4; $red++) {
        $this->world->claude('site', commits('page.html'));
        $this->world->checks('acme/site', (string) part('site')->branch, passed: false);
        $this->world->settle();
    }

    $this->world->forget('site');
    $this->world->minutes(20);
    $failures = storyReportsOf('site')->filter(fn (string $report): bool => str_starts_with($report, 'failure'))->values();

    expect($failures)->toHaveCount(1)
        ->and($failures[0])->toContain('still fails the automated checks')->toContain('(failing: tests)')
        ->and(textsSentTo($this->world, 'main')->filter(fn (string $text): bool => str_contains($text, 'still fails the automated checks')))->toHaveCount(1)
        ->and(StackListing::state(part('site')))->toBe('failed');
    $push->shouldHaveReceived('send')->withArgs(fn (PushEvent $event, Thread $thread, array $people, string $body): bool => $event === PushEvent::NeedsYou && $people[0]->is($this->jane) && $body === 'Sub-thread site failed and needs you.')->once();
});

it('tells the main thread when CI turns red after the pull request opened and Yak finds nothing to change', function (): void {
    planByEmail($this, ['site' => 'acme/site', 'docs' => 'acme/docs']);
    $this->world->claude('docs', commits('report.md'));
    $this->world->claude('site', commits('page.html'));
    array_map(fn () => $this->world->claude('main', fn (): string => 'Noted.'), range(1, 6));
    $this->world->settle();
    $branch = (string) part('site')->branch;
    $this->world->checks('acme/site', $branch, passed: true);
    $this->world->settle();
    $this->world->claude('site', commits('page.html'));
    $this->actingAs($this->jane)->post(route('threads.messages.store', part('site')), ['message' => 'Make the title bigger.'])->assertSessionHasNoErrors();
    $this->world->settle();
    $this->world->claude('site', fn (): string => 'Nothing I can change.');
    $this->world->checks('acme/site', $branch, passed: false);
    $this->world->settle();

    expect(storyReportsOf('site')->last())->toStartWith('failure: ')->toContain('https://github.com/acme/site/pull/' . storyPullRequestOf('site'))
        ->and(StackListing::state(part('site')))->toBe('failed');

    // A person runs the checks again on GitHub.
    $this->world->checks('acme/site', $branch, passed: true);
    $this->world->settle();

    expect(StackListing::state(part('site')))->not->toBe('failed');
});

it('moves the plan on when one part needed no change', function (): void {
    planByEmail($this, ['site' => 'acme/site', 'docs' => 'acme/docs'], needsJointTest: true);
    $this->world->claude('site', commits('page.html'));
    $this->world->claude('docs', fn (): string => 'The docs are right already, nothing to change.');
    $this->world->claude('main', fn (): string => 'Both parts reported.');
    $this->world->settle();
    $this->world->claude('main', function (Thread $thread, string $text, WholeJobWorld $world): string {
        $world->tool($thread, 'report_joint_test', ['passed' => true, 'summary' => 'The page works.']);

        return 'The page works.';
    });
    $this->world->checks('acme/site', (string) part('site')->branch, passed: true);
    $this->world->settle();

    expect(mainThread()->plan->joint_test_state)->toBe(JointTestState::Passed)
        ->and(textsSentTo($this->world, 'main')->last())->toContain('Not part of this test: docs needed no change.')
        ->and(mainThread()->all_ready_notified_at)->not->toBeNull();
    Mail::assertSent(ThreadNoticeMail::class, fn (ThreadNoticeMail $mail): bool => str_starts_with($mail->envelope()->subject, 'Ready for review: ') && str_contains($mail->render(), 'Needed no change'));
});

it('is ready when a person closed the pull request of one part', function (): void {
    planByEmail($this, ['site' => 'acme/site', 'docs' => 'acme/docs']);
    $this->world->claude('site', commits('page.html'));
    $this->world->claude('docs', commits('report.md'));
    $this->world->claude('main', fn (): string => 'Both parts reported.');
    $this->world->settle();
    $this->world->checks('acme/docs', (string) part('docs')->branch, passed: true);
    $this->world->settle();
    $this->world->close('acme/docs', storyPullRequestOf('docs'));
    $this->world->settle();

    expect(mainThread()->all_ready_notified_at)->toBeNull();

    $this->world->checks('acme/site', (string) part('site')->branch, passed: true);
    $this->world->settle();

    expect(mainThread()->all_ready_notified_at)->not->toBeNull();
});

it('sends only the parts that the joint test blames back to work', function (): void {
    planByEmail($this, ['site' => 'acme/site', 'docs' => 'acme/docs'], needsJointTest: true);
    $this->world->claude('site', commits('page.html'));
    $this->world->claude('docs', commits('report.md'));
    $this->world->claude('main', fn (): string => 'Both parts reported.');
    $this->world->claude('main', function (Thread $thread, string $text, WholeJobWorld $world): string {
        $world->log[] = $world->tool($thread, 'report_joint_test', ['passed' => false, 'summary' => 'The page is empty.', 'must_change' => ['page']]);
        $world->tool($thread, 'report_joint_test', ['passed' => false, 'summary' => 'docs works as planned. site shows an empty page, so site must change.', 'must_change' => ['site']]);

        return 'The test failed.';
    });
    $this->world->settle();
    $this->world->checks('acme/site', (string) part('site')->branch, passed: true);
    $this->world->checks('acme/docs', (string) part('docs')->branch, passed: true);
    $this->world->settle();

    expect(implode("\n", $this->world->log))->toContain('No part has the key page. The keys are site, docs.')
        ->and(part('site')->runs()->count())->toBe(2)
        ->and(part('docs')->runs()->count())->toBe(1);
});

it('gives new work a pull request after a merged thread was opened again', function (): void {
    $this->world->claude('main', commits('src/report.php'));
    $this->withBasicAuth('yak', 'secret')->postJson('/webhooks/email', forwardedMail($this->jane, 'Fwd: Monthly report', "In acme/api: please add a monthly report.\n\nWe need it."))->assertOk();
    $this->world->settle();
    $this->world->checks('acme/api', (string) mainThread()->branch, passed: true);
    $this->world->settle();
    $this->world->merge('acme/api', 101);
    $this->world->settle();
    $this->world->minutes(2);
    expect(mainThread()->isOpen())->toBeFalse();

    $this->actingAs($this->jane)->post(route('threads.reopen', mainThread()))->assertSessionHasNoErrors();
    $this->world->claude('main', fn (): string => 'It is merged.');
    $this->actingAs($this->jane)->post(route('threads.messages.store', mainThread()), ['message' => 'What is left?'])->assertSessionHasNoErrors();
    $this->world->settle();
    $this->world->minutes(2);

    // A question alone leaves the merged pull request where it is.
    expect($this->world->github->pulls)->toHaveCount(1)
        ->and(mainThread()->primaryRepository)->pull_request_number->toBe(101)->pull_request_state->toBe('merged');

    $this->world->claude('main', commits('src/yearly.php'));
    $this->actingAs($this->jane)->post(route('threads.messages.store', mainThread()), ['message' => 'Add a yearly report too.'])->assertSessionHasNoErrors();
    $this->world->settle();
    $this->world->minutes(2);
    $this->world->checks('acme/api', (string) mainThread()->branch, passed: true);
    $this->world->settle();

    expect($this->world->github->pulls)->toHaveCount(2)
        ->and(mainThread()->primaryRepository)->pull_request_number->toBe(102)->pull_request_state->toBe('open')->ci_status->toBe('passing')
        ->and(mainThread()->pullRequestTask())->pr_number->toBe(102)->pr_merged_at->toBeNull()
        ->and(app(OpenPullRequest::class)->canOpen(mainThread(), $this->jane))->toBeFalse()
        ->and(app(ThreadFamilyWork::class)->reasonToStayOpen(mainThread()))->toBe('A pull request is still open.');

    $this->world->merge('acme/api', 102);
    $this->world->settle();
    $this->world->minutes(2);

    expect(mainThread()->isOpen())->toBeFalse();
});

it('closes a family whose sub-thread gave its work to the main thread when the pull request is merged', function (): void {
    $this->world->claude('main', function (Thread $thread, string $text, WholeJobWorld $world): string {
        $world->sandboxes->commit($thread, 'src/report.php', 'Start the report');
        $world->tool($thread, 'spawn_thread', ['name' => 'helper', 'brief' => 'Write the query.', 'kind' => 'implement']);

        return 'Started a helper.';
    });
    $this->withBasicAuth('yak', 'secret')->postJson('/webhooks/email', forwardedMail($this->jane, 'Fwd: Monthly report', "In acme/api: please add a monthly report.\n\nWe need it."))->assertOk();
    $this->world->claude('helper', commits('src/query.php'));
    $this->world->claude('main', fn (): string => 'Took the work in.');
    $this->world->settle();
    $this->world->minutes(12);
    $this->world->checks('acme/api', (string) mainThread()->branch, passed: true);
    $this->world->settle();
    $this->world->merge('acme/api', 101);
    $this->world->settle();
    $this->world->minutes(3);

    expect(mainThread()->isOpen())->toBeFalse()->and(ThreadRepository::query()->whereNotNull('pull_request_number')->count())->toBe(1);
});

it('records the walkthrough of a part after its pull request and gives way to a message', function (): void {
    planByEmail($this, ['site' => 'acme/site', 'docs' => 'acme/docs']);
    $this->world->claude('docs', commits('report.md'));
    $this->world->claude('site', function (Thread $thread, string $text, WholeJobWorld $world): string {
        $world->sandboxes->commit($thread, 'page.html', 'Add the page');
        $world->tool($thread, 'request_walkthrough');

        return 'Added the page.';
    });
    $this->world->claude('main', fn (): string => 'Both parts reported.');
    $this->world->settle();
    $this->world->checks('acme/site', (string) part('site')->branch, passed: true);
    $this->world->checks('acme/docs', (string) part('docs')->branch, passed: true);
    $this->world->settle();
    $this->world->claude('site', commits('page.html'));
    $this->actingAs($this->jane)->post(route('threads.messages.store', part('site')), ['message' => 'Make the title bigger.'])->assertSessionHasNoErrors();
    $this->world->settle();
    $this->world->claude('main', fn (): string => 'Noted.');
    $this->world->claude('site', fn (): string => 'Recorded the walkthrough.');
    $this->world->settle();
    $this->world->minutes(2);

    expect(part('site')->walkthrough_requested_at)->toBeNull();
});
