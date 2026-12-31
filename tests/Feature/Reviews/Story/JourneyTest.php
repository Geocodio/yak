<?php

use App\Enums\JointTestState;
use App\Enums\TaskStatus;
use App\Mail\ThreadNoticeMail;
use App\Models\ClaudeAccount;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\User;
use App\Services\Threads\ThreadRequestStatus;
use Illuminate\Support\Facades\Mail;
use Tests\Support\WholeJobWorld;

require_once __DIR__ . '/helpers.php';

afterEach(function (): void {
    $this->world->clean();
    expect($this->world->jobErrors)->toBe([]);
});

it('takes a job from the email to the merge, past a dead Claude and a red CI', function (): void {
    $world = reviewsG1Story($this, 'acme/api');
    $world->claude('main', function (Thread $thread, string $text, WholeJobWorld $world): string {
        $world->sandboxes->commit($thread, 'src/report.php', 'Half of the report');

        return 'CRASH';
    });
    $world->claude('main', reviewsG1Commits('src/report.php'));
    reviewsG1Email($this);
    $world->later(6, 'yak:reap-orphaned-tasks');
    $branch = (string) reviewsG1Main()->branch;
    expect($world->turns)->toHaveCount(2)
        ->and(reviewsG1Main()->headTask()->status)->toBe(TaskStatus::AwaitingCi)
        ->and($world->github->pulls)->toBe([]);

    $world->claude('main', reviewsG1Commits('src/report.php'));
    $world->checks('acme/api', $branch, passed: false);
    $world->settle();
    expect(reviewsG1Main()->headTask())->status->toBe(TaskStatus::AwaitingCi)->error_log->toBeNull()
        ->and($world->sandboxes->commitCount('acme/api', "main..{$branch}"))->toBe(3)
        ->and($world->github->pulls)->toBe([]);

    reviewsG1Green($this, 'acme/api', reviewsG1Main());
    expect($world->github->pulls)->toHaveCount(1)->and(reviewsG1Main()->title)->toBe('Monthly report export');

    $world->merge('acme/api', 101);
    $world->settle();
    $world->later(2, 'yak:thread-sandboxes');
    expect($world->github->pulls[0]['merged'])->toBeTrue()
        ->and(reviewsG1Main()->isOpen())->toBeFalse();
});

it('takes a plan from its parts to one ready message when a part needed no change', function (): void {
    $world = reviewsG1Story($this, 'acme/api', 'acme/docs');
    reviewsG1Plan($this, ['api', 'docs'], needsJointTest: true);
    $world->claude('api', reviewsG1Commits('page.html'));
    $world->claude('docs', fn (): string => 'The docs are right already, nothing to change.');
    $world->claude('main', fn (): string => 'Both parts reported.');
    reviewsG1Email($this);

    // A part waits for CI also in the repository of the main thread.
    expect(reviewsG1Part('api')->headTask()->status)->toBe(TaskStatus::AwaitingCi)
        ->and($world->github->pulls)->toBe([])
        ->and(reviewsG1Main()->all_ready_notified_at)->toBeNull();

    $world->claude('main', function (Thread $thread, string $text, WholeJobWorld $world): string {
        $world->tool($thread, 'report_joint_test', ['passed' => true, 'summary' => 'The page works.']);

        return 'The page works.';
    });
    reviewsG1Green($this, 'acme/api', reviewsG1Part('api'));

    expect(reviewsG1Main()->plan->joint_test_state)->toBe(JointTestState::Passed)
        ->and(collect($world->turns)->where('thread', 'main')->last()['text'])->toContain('Not part of this test: docs needed no change.')
        ->and(reviewsG1Main()->all_ready_notified_at)->not->toBeNull();
    Mail::assertSent(ThreadNoticeMail::class, fn (ThreadNoticeMail $mail): bool => str_starts_with($mail->envelope()->subject, 'Ready for review: ') && str_contains($mail->render(), 'Needed no change'));
});

it('keeps a second request through a stop until a person goes on, and runs it in their name', function (): void {
    $world = reviewsG1Story($this, 'acme/api');
    $priya = User::factory()->create(['name' => 'Priya Shah']);
    $this->actingAs($this->jane)->post(route('threads.store'), ['repo' => 'acme/api', 'mode' => 'fix', 'description' => 'Add the monthly report.'])->assertSessionHasNoErrors();
    $world->settle();
    // Claude works for Jane when Priya writes, so her request waits for its own turn.
    reviewsG1Say($this, $priya, reviewsG1Main(), 'Add a total row too.');
    $world->settle();

    $this->actingAs($this->jane)->post(route('threads.stop', reviewsG1Main()))->assertSessionHasNoErrors();
    $world->claude('main', reviewsG1Commits('src/total.php'));
    $world->settle();
    // Yak starts stopped work again only when a worker died, and here a person pressed Stop.
    $world->later(46, 'yak:reap-orphaned-tasks', 'yak:recover-stopped-tasks');
    expect(ThreadRequestStatus::for(reviewsG1Main())['key'])->toBe('stopped')
        ->and(ThreadRequestStatus::scope(Thread::query(), ['stopped'])->count())->toBe(1)
        ->and(reviewsG1Main()->headTask()->stop_summary)->toBe('Jane Cooper stopped this request.')
        ->and($world->turns)->toBe([]);

    $this->actingAs($priya)->post(route('threads.queue.resume', reviewsG1Main()))->assertSessionHasNoErrors();
    $world->settle();
    reviewsG1Green($this, 'acme/api', reviewsG1Main());

    expect($world->turns)->toHaveCount(1)
        ->and($world->turns[0]['text'])->toContain('total row')->toContain('Priya')
        ->and(TaskRun::query()->orderBy('id')->pluck('driver_user_id')->all())->toBe([$this->jane->id, $priya->id])
        ->and($world->github->pulls)->toHaveCount(1);
});

it('keeps work from during a merge and opens a second pull request for it', function (): void {
    $world = reviewsG1Story($this, 'acme/api');
    $world->claude('main', reviewsG1Commits('src/report.php'));
    reviewsG1Email($this);
    reviewsG1Green($this, 'acme/api', reviewsG1Main());

    reviewsG1Say($this, $this->jane, reviewsG1Main(), 'Add a total row.');
    $world->claude('main', function (Thread $thread, string $text, WholeJobWorld $world): string {
        $world->merge('acme/api', 101);
        $world->sandboxes->commit($thread, 'src/total.php', 'Add the total row');

        return 'Added the total row.';
    });
    $world->settle();
    reviewsG1Green($this, 'acme/api', reviewsG1Main());

    expect($world->github->pulls)->toHaveCount(2)
        ->and($world->github->pulls[1]['state'])->toBe('open')
        ->and($world->sandboxes->changedFiles('acme/api', 'main', $world->github->pulls[1]['head']))->toBe(['src/total.php'])
        ->and(reviewsG1Main()->isOpen())->toBeTrue()
        ->and(reviewsG1Main()->primaryRepository)->pull_request_number->toBe(102)->pull_request_state->toBe('open')->ci_status->toBe('passing')
        ->and(reviewsG1Main()->pullRequestTask())->pr_number->toBe(102)->pr_merged_at->toBeNull();
});

it('opens a new pull request for new work in a merged thread that was opened again', function (): void {
    $world = reviewsG1Story($this, 'acme/api');
    $world->claude('main', reviewsG1Commits('src/report.php'));
    reviewsG1Email($this);
    reviewsG1Green($this, 'acme/api', reviewsG1Main());
    $world->merge('acme/api', 101);
    $world->settle();
    $world->later(2, 'yak:thread-sandboxes');
    expect(reviewsG1Main()->isOpen())->toBeFalse();

    $this->actingAs($this->jane)->post(route('threads.reopen', reviewsG1Main()))->assertSessionHasNoErrors();
    $world->claude('main', fn (): string => 'It is merged.');
    reviewsG1Say($this, $this->jane, reviewsG1Main(), 'What is left?');
    $world->settle();
    // A question alone leaves the merged pull request where it is.
    expect($world->github->pulls)->toHaveCount(1)
        ->and(reviewsG1Main()->primaryRepository)->pull_request_number->toBe(101)->pull_request_state->toBe('merged');

    $world->claude('main', reviewsG1Commits('src/yearly.php'));
    reviewsG1Say($this, $this->jane, reviewsG1Main(), 'Add a yearly report too.');
    $world->settle();
    reviewsG1Green($this, 'acme/api', reviewsG1Main());

    expect($world->github->pulls)->toHaveCount(2)
        ->and(reviewsG1Main()->primaryRepository)->pull_request_number->toBe(102)->pull_request_state->toBe('open');
});

it('sends nothing of a private family to GitHub until its owner agrees', function (): void {
    $world = reviewsG1Story($this, 'acme/api', 'acme/site');
    $priya = User::factory()->create(['name' => 'Priya Shah']);
    $personal = ClaudeAccount::factory()->create(['owner_user_id' => $this->jane->id]);
    reviewsG1Plan($this, ['site']);
    $world->claude('site', reviewsG1Commits('page.html'));
    $world->claude('main', fn (): string => 'Noted.');
    $this->actingAs($this->jane)->post(route('threads.store'), ['repo' => 'acme/api', 'mode' => 'fix', 'description' => 'Add the monthly report.', 'claude_account_id' => $personal->id])->assertSessionHasNoErrors();
    $this->actingAs($this->jane)->put(route('threads.share.update', reviewsG1Main()), ['mode' => 'only_me'])->assertSessionHasNoErrors();
    $world->settle();
    $world->later(20, 'yak:deliver-stack-results', 'yak:thread-sandboxes');
    $branch = (string) reviewsG1Part('site')->branch;

    expect($world->github->pulls)->toBe([])
        ->and($world->sandboxes->branchHead('acme/site', $branch))->toBeNull();

    $this->actingAs($priya)->post(route('threads.pull-request.store', reviewsG1Main()), ['acknowledged_private_publish' => true])->assertNotFound();
    expect($world->sandboxes->branchHead('acme/site', $branch))->toBeNull();

    $this->actingAs($this->jane)->post(route('threads.pull-request.store', reviewsG1Main()), ['acknowledged_private_publish' => true])->assertSessionHasNoErrors();
    $world->settle();
    reviewsG1Green($this, 'acme/site', reviewsG1Part('site'));

    expect(array_column($world->github->pulls, 'repo'))->toBe(['acme/site']);
});

it('takes a thread without a repository to a pull request in the repository that it adds', function (): void {
    $world = reviewsG1Story($this, 'acme/docs');
    Repository::workspace();
    $world->claude('main', function (Thread $thread, string $text, WholeJobWorld $world): string {
        $answer = $world->tool($thread, 'add_repository', ['repo' => 'acme/docs', 'reason' => 'The report belongs there.']);
        expect($answer)->toContain('Added acme/docs');
        $world->sandboxes->commit($thread, 'docs/report.md', 'Describe the report', (string) $thread->repositories()->where('repo', 'acme/docs')->value('sandbox_path'));

        return 'Described the report.';
    });
    $this->actingAs($this->jane)->post(route('threads.store'), ['repo' => Repository::WORKSPACE_SLUG, 'mode' => 'fix', 'description' => 'Describe the monthly report.'])->assertSessionHasNoErrors();
    $world->settle();
    $row = reviewsG1Main()->repositories()->where('repo', 'acme/docs')->sole();
    $world->checks('acme/docs', (string) $row->branch, passed: true);
    $world->settle();

    expect(array_column($world->github->pulls, 'repo'))->toBe(['acme/docs'])
        ->and($row->refresh()->pull_request_number)->toBe(101);

    $world->merge('acme/docs', 101);
    $world->settle();

    expect($row->refresh()->pull_request_state)->toBe('merged');
});
