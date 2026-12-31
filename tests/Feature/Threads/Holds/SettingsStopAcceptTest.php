<?php

use App\Enums\RunnerState;
use App\Enums\ThreadKind;
use App\Http\Controllers\Threads\ThreadSettingsAcceptController;
use App\Http\Resources\SettingsStopData;
use App\Jobs\Threads\AcceptThreadSettingsJob;
use App\Jobs\Threads\InspectSettingsStopJob;
use App\Jobs\Threads\RefreshHoldAnswerersJob;
use App\Models\ActionRun;
use App\Models\Repository;
use App\Models\StepHold;
use App\Models\TaskLog;
use App\Models\Thread;
use App\Models\ThreadEvent;
use App\Models\User;
use App\Models\YakTask;
use App\Services\CoOwner\GitHubWriteAccess;
use App\Services\Remote\ActionRuns;
use App\Services\Remote\RemoteRead;
use App\Services\Threads\Contracts\BrokerStreams;
use App\Services\Threads\Holds\SettingsBaseline;
use App\Services\Threads\Holds\SettingsStopInspector;
use App\Services\Threads\ThreadDriver;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/../../../Support/ThreadTurnHelpers.php';

const HOLD_REWRITE_MAIN = '{"permissions":{"allow":["Read"]}}';
const HOLD_REWRITE_CURL = '{"permissions":{"allow":["Read","Bash(curl:*)"]}}';

function holdRewriteStop(array $overrides = []): array
{
    return ['file' => '/workspace/.claude/settings.json', 'content' => HOLD_REWRITE_CURL, 'isAbsent' => false, 'isTooLarge' => false, 'toolUseId' => 'toolu_settings', 'threadId' => 0, 'at' => '2026-12-21T09:41:00+00:00', 'inspection' => null, ...$overrides];
}

beforeEach(function () {
    freezeTestClock();
    $this->repository = Repository::factory()->create(['slug' => 'acme/storefront', 'github_full_name' => 'acme/storefront', 'default_branch' => 'main']);
    $this->dana = User::factory()->create(['name' => 'Dana Scully', 'github_id' => 701]);
    $this->reader = User::factory()->create(['name' => 'Sam Reader', 'github_id' => 702]);
    $this->thread = Thread::factory()->create([
        'repo' => 'acme/storefront', 'owner_user_id' => $this->dana->id, 'branch' => 'yak/fix-cart',
        'sandbox_container' => 'yak-thread-1', 'sandbox_state' => 'running', 'runner_state' => RunnerState::Idle,
        'settings_changed_at' => now(), 'settings_baseline' => ['project' => hash('sha256', HOLD_REWRITE_MAIN)], 'settings_baseline_content' => HOLD_REWRITE_MAIN,
        'settings_stop' => holdRewriteStop(),
    ]);
    RemoteRead::put(GitHubWriteAccess::readKey($this->repository, $this->dana), 'write');
    RemoteRead::put(GitHubWriteAccess::readKey($this->repository, $this->reader), 'read');
});

/** GitHub with the default branch's file and, for the thread's branch, its own file or none (404). */
function holdRewriteAcceptGitHub(?string $main = HOLD_REWRITE_MAIN, ?string $branch = null, int $branchStatus = 200, string $pullRequestTitle = 'Allow CI tools', ?string $mergeBase = HOLD_REWRITE_MAIN): void
{
    configureFakeGitHubApp();
    Http::fake([
        ...gitHubTokenFake(),
        'api.github.com/repos/acme/storefront/branches/main' => Http::response(['commit' => ['sha' => str_repeat('a', 40)]]),
        'api.github.com/repos/acme/storefront/branches/yak%2Ffix-cart' => $branch === null && $branchStatus === 200 ? Http::response(['message' => 'Branch not found'], 404) : Http::response(['commit' => ['sha' => str_repeat('b', 40)]], $branchStatus),
        'api.github.com/repos/acme/storefront/commits/*/pulls' => Http::response([['number' => 412, 'title' => $pullRequestTitle, 'html_url' => 'https://github.com/acme/storefront/pull/412', 'merged_at' => '2026-12-21T10:02:00Z']]),
        'api.github.com/repos/acme/storefront/commits*' => Http::response([['sha' => str_repeat('c', 40), 'commit' => ['message' => "Allow curl in CI\n\nDetails", 'author' => ['name' => 'Dana', 'date' => '2026-12-21T09:40:00Z']]]]),
        'api.github.com/repos/acme/storefront/compare/*' => Http::response(['status' => 'diverged', 'merge_base_commit' => ['sha' => str_repeat('d', 40)]]),
        'api.github.com/repos/acme/storefront/contents/*' => function ($request) use ($main, $branch, $mergeBase) {
            $content = match (true) {
                str_contains($request->url(), str_repeat('a', 40)) => $main,
                str_contains($request->url(), str_repeat('d', 40)) => $mergeBase,
                default => $branch,
            };

            return $content === null ? Http::response(['message' => 'Not Found'], 404) : Http::response($content);
        },
    ]);
}

function holdRewriteAccept(Thread $thread, User $by, ?string $hash = null): ActionRun
{
    $run = ActionRuns::start($thread, ThreadSettingsAcceptController::KIND, $by);
    (new AcceptThreadSettingsJob($run->id, $thread->id, $by->id, $hash ?? hash('sha256', HOLD_REWRITE_CURL)))->handle();

    return $run->refresh();
}

it('keeps what the settings check saw on the stop and queues the look at GitHub', function () {
    Queue::fake();
    [$thread] = runningTurnFor();

    app(ThreadDriver::class)->handle(app(BrokerStreams::class)->pushOut('threads:' . $thread->id, 1, 1, ['type' => 'runner', 'event' => 'auto_mode_unavailable', 'permissionMode' => null, 'reason' => 'repository_settings', 'file' => '/workspace/.claude/settings.json', 'setting' => 'changed during the session', 'blocked' => true, 'settingsChanged' => true, 'content' => HOLD_REWRITE_CURL, 'isAbsent' => false, 'isTooLarge' => false, 'toolUseId' => 'toolu_edit']));

    expect($thread->fresh()->settings_stop)->toMatchArray(['file' => '/workspace/.claude/settings.json', 'content' => HOLD_REWRITE_CURL, 'isTooLarge' => false, 'toolUseId' => 'toolu_edit', 'threadId' => $thread->id]);
    Queue::assertPushed(InspectSettingsStopJob::class, fn (InspectSettingsStopJob $job): bool => $job->ownerThreadId === $thread->id);
});

it('shows the change, the step and who may answer on the stop card', function () {
    Http::preventStrayRequests();

    $this->actingAs($this->dana)->get(route('threads.show', $this->thread))->assertInertia(fn ($page) => $page
        ->where('settingsStop.variant', 'self')
        ->where('settingsStop.file', '.claude/settings.json')
        ->where('settingsStop.changedByStep', ['toolUseId' => 'toolu_settings', 'isInOtherThread' => true, 'label' => null])
        ->where('settingsStop.diff', [['type' => 'remove', 'text' => HOLD_REWRITE_MAIN], ['type' => 'add', 'text' => HOLD_REWRITE_CURL]])
        ->where('settingsStop.addedAllowRules', ['Bash(curl:*)'])
        ->where('settingsStop.changesMoreThanAllowRules', false)
        ->where('settingsStop.contentHash', hash('sha256', HOLD_REWRITE_CURL))
        ->where('settingsStop.canAccept', true)
        ->where('settingsStop.canReset', true)
        ->where('settingsStop.answerers.0.firstName', 'Dana'));
    $this->actingAs($this->reader)->get(route('threads.show', $this->thread))->assertInertia(fn ($page) => $page
        ->where('settingsStop.canAccept', false)
        ->where('settingsStop.canReset', false));
});

it('names why nobody may accept a change, from the stop and the baseline alone', function (array $stop, ?string $reason, ?string $compared = HOLD_REWRITE_MAIN) {
    $thread = (new Thread)->forceFill(['settings_stop' => holdRewriteStop($stop), 'settings_baseline' => ['project' => hash('sha256', HOLD_REWRITE_MAIN)], 'settings_baseline_content' => $compared]);

    expect(SettingsBaseline::acceptBlockedReason($thread))->toBe($reason);
})->with([
    'an added allow rule' => [[], null],
    'disableAutoMode' => [['content' => '{"disableAutoMode":"disable"}'], 'turns_auto_mode_off'],
    'disableAutoMode in the permissions' => [['content' => '{"permissions":{"disableAutoMode":"disable"}}'], 'turns_auto_mode_off'],
    'another default mode' => [['content' => '{"permissions":{"defaultMode":"bypassPermissions"}}'], 'turns_auto_mode_off'],
    'hooks off' => [['content' => '{"disableAllHooks":true}'], 'turns_hooks_off'],
    'not json' => [['content' => '{'], 'unreadable'],
    'not an object' => [['content' => '[]'], 'unreadable'],
    'two byte order marks' => [['content' => "\u{FEFF}\u{FEFF}{}"], 'unreadable'],
    'content nobody could read' => [['content' => null], 'unreadable'],
    'too large' => [['content' => null, 'isTooLarge' => true], 'too_large'],
    'redacted' => [['isRedacted' => true], 'baseline_unknown'],
    'no file named' => [['file' => null], 'put_back'],
    'put back' => [['content' => HOLD_REWRITE_MAIN], 'put_back'],
    'managed settings' => [['file' => '/etc/claude-code/managed-settings.json', 'content' => '{}'], 'other_file'],
    'another file that is gone again' => [['file' => '/workspace/.claude/settings.local.json', 'isAbsent' => true], 'put_back'],
    'the local file' => [['file' => '/workspace/.claude/settings.local.json'], 'other_file'],
    'baseline without its content' => [[], 'baseline_unknown', null],
    'baseline with other content' => [[], 'baseline_unknown', HOLD_REWRITE_CURL],
]);

it('refuses in the request and on the card a change nobody may accept, and offers the reset', function () {
    Queue::fake();
    $this->thread->forceFill(['settings_stop' => holdRewriteStop(['content' => '{"disableAutoMode":true}'])])->save();

    expect(SettingsStopData::for($this->thread, $this->dana))->canAccept->toBeFalse()->acceptBlockedReason->toBe('turns_auto_mode_off')->canReset->toBeTrue();
    $this->actingAs($this->dana)->postJson(route('threads.settings.accept', $this->thread), ['hash' => hash('sha256', '{"disableAutoMode":true}')])->assertStatus(422);

    Queue::assertNothingPushed();
});

it('answers 409 to an acceptance on a thread the settings check did not stop', function () {
    Queue::fake();
    $this->thread->forceFill(['settings_changed_at' => null])->save();

    $this->actingAs($this->dana)->postJson(route('threads.settings.accept', $this->thread), ['hash' => hash('sha256', HOLD_REWRITE_CURL)])->assertStatus(409);

    Queue::assertNothingPushed();
});

it('checks again in the job that the person may still answer', function () {
    RemoteRead::put(GitHubWriteAccess::readKey($this->repository, $this->dana), 'read');

    $run = holdRewriteAccept($this->thread, $this->dana);

    expect($run->message)->toBe('You cannot accept the settings of this thread.')
        ->and($this->thread->fresh()->settings_accepted)->toBeNull();
});

it('takes no acceptance from a thread in its parent sandbox, also in the job', function () {
    $child = Thread::factory()->child($this->thread)->create(['kind' => ThreadKind::Research, 'sandbox_container' => 'yak-thread-1', 'settings_changed_at' => now(), 'settings_stop' => holdRewriteStop()]);

    expect(holdRewriteAccept($child, $this->dana)->message)->toBe('You cannot accept the settings of this thread.')
        ->and($child->fresh()->settings_accepted)->toBeNull();
});

it('accepts nothing when the stop changed while GitHub answered', function () {
    configureFakeGitHubApp();
    Http::fake([
        ...gitHubTokenFake(),
        'api.github.com/repos/acme/storefront/branches/main' => Http::response(['commit' => ['sha' => str_repeat('a', 40)]]),
        'api.github.com/repos/acme/storefront/branches/yak%2Ffix-cart' => function () {
            $this->thread->fresh()->forceFill(['settings_stop' => holdRewriteStop(['content' => '{}'])])->save();

            return Http::response(['message' => 'Branch not found'], 404);
        },
        'api.github.com/repos/acme/storefront/contents/*' => Http::response(HOLD_REWRITE_MAIN),
    ]);

    expect(holdRewriteAccept($this->thread, $this->dana)->message)->toBe('The settings changed again. Check the new change.')
        ->and($this->thread->fresh()->settings_accepted)->toBeNull();
});

it('keeps the first stop until a later line names the file the first did not', function () {
    $this->thread->forceFill(['settings_stop' => null])->save();
    $record = fn (?string $file, string $content): bool => SettingsBaseline::recordStop($this->thread, ['file' => $file, 'content' => $content]);

    expect($record(null, 'one'))->toBeTrue()
        ->and($record(null, 'two'))->toBeFalse()
        ->and($record('/workspace/.claude/settings.json', 'three'))->toBeTrue()
        ->and($record('/workspace/.claude/settings.local.json', 'four'))->toBeFalse()
        ->and($this->thread->fresh()->settings_stop['content'])->toBe('three');
});

it('stores no finding on a stop that was replaced while GitHub answered', function () {
    configureFakeGitHubApp();
    Http::fake([
        ...gitHubTokenFake(),
        'api.github.com/repos/acme/storefront/branches/main' => function () {
            $this->thread->fresh()->forceFill(['settings_stop' => holdRewriteStop(['at' => '2026-12-21T11:00:00+00:00'])])->save();

            return Http::response(['commit' => ['sha' => str_repeat('a', 40)]]);
        },
        'api.github.com/repos/acme/storefront/branches/yak%2Ffix-cart' => Http::response(['message' => 'Branch not found'], 404),
        'api.github.com/repos/acme/storefront/contents/*' => Http::response(HOLD_REWRITE_MAIN),
    ]);

    app(SettingsStopInspector::class)->inspect($this->thread);

    expect($this->thread->fresh()->settings_stop['inspection'])->toBeNull();
});

it('asks GitHub nothing about a change to another file than the project settings', function () {
    Http::preventStrayRequests();
    $this->thread->forceFill(['settings_stop' => holdRewriteStop(['file' => '/workspace/.claude/settings.local.json'])])->save();

    app(SettingsStopInspector::class)->inspect($this->thread);

    expect($this->thread->fresh()->settings_stop['inspection']['variant'])->toBe('self')
        ->and(SettingsStopData::for($this->thread->fresh(), $this->dana)['file'])->toBe('.claude/settings.local.json');
});

it('gives a viewer who may not answer no more about the people than the card shows', function () {
    $card = SettingsStopData::for($this->thread, $this->reader);

    expect($card)->canAccept->toBeFalse()->canReset->toBeFalse()
        ->and(array_keys($card['answerers'][0]))->toBe(['id', 'name', 'firstName', 'initials', 'avatarUrl', 'colour']);
});

it('names the commit of a branch that changes the settings, and the pull request that changed them on main', function () {
    holdRewriteAcceptGitHub(branch: HOLD_REWRITE_CURL);
    (new InspectSettingsStopJob($this->thread->id))->handle(app(SettingsStopInspector::class));

    $this->actingAs($this->dana)->get(route('threads.show', $this->thread))->assertInertia(fn ($page) => $page
        ->where('settingsStop.variant', 'branch')
        ->where('settingsStop.changedInCommit', ['sha' => str_repeat('c', 40), 'message' => 'Allow curl in CI', 'branch' => 'yak/fix-cart', 'url' => 'https://github.com/acme/storefront/commit/' . str_repeat('c', 40)])
        ->where('settingsStop.canAccept', false)
        ->where('settingsStop.acceptBlockedReason', 'branch_commit')
        ->where('settingsStop.canReset', false)
        ->where('settingsStop.resetBlockedReason', 'branch_commit'));
});

it('says the settings changed on main when the checkout holds what main holds now', function () {
    holdRewriteAcceptGitHub(main: HOLD_REWRITE_CURL);
    (new InspectSettingsStopJob($this->thread->id))->handle(app(SettingsStopInspector::class));

    $this->actingAs($this->dana)->get(route('threads.show', $this->thread))->assertInertia(fn ($page) => $page
        ->where('settingsStop.variant', 'main')
        ->where('settingsStop.mainChangedIn', ['prNumber' => 412, 'title' => 'Allow CI tools', 'mergedAt' => '2026-12-21T10:02:00Z'])
        ->where('settingsStop.canAccept', false)
        ->where('settingsStop.acceptBlockedReason', 'main_changed')
        ->where('settingsStop.canReset', true));
});

it('queues the acceptance of the change the person saw, without asking GitHub in the request', function () {
    Queue::fake();
    Http::preventStrayRequests();

    $this->actingAs($this->dana)->postJson(route('threads.settings.accept', $this->thread), ['hash' => hash('sha256', HOLD_REWRITE_CURL)])->assertStatus(202);

    Queue::assertPushed(AcceptThreadSettingsJob::class);
    expect(ActionRun::query()->where('kind', 'settings.accept')->sole()->status)->toBe('pending');
});

it('answers 409 when the change is not the one the person saw, and 403 to a person who may not answer', function () {
    Queue::fake();

    $this->actingAs($this->dana)->postJson(route('threads.settings.accept', $this->thread), ['hash' => hash('sha256', HOLD_REWRITE_MAIN)])->assertStatus(409);
    $this->actingAs($this->reader)->postJson(route('threads.settings.accept', $this->thread), ['hash' => hash('sha256', HOLD_REWRITE_CURL)])->assertForbidden();

    Queue::assertNothingPushed();
});

it('lets the thread go on with the accepted change in the same session', function () {
    holdRewriteAcceptGitHub();
    $task = YakTask::factory()->create(['thread_id' => $this->thread->id, 'repo' => 'acme/storefront']);
    $hold = StepHold::factory()->create(['thread_id' => $this->thread->id]);

    $run = holdRewriteAccept($this->thread, $this->dana);
    $thread = $this->thread->fresh();

    expect($run->status)->toBe('done')
        ->and($thread->settings_changed_at)->toBeNull()
        ->and($thread->settings_stop)->toBeNull()
        ->and($thread->settings_accepted)->toBe(['project' => hash('sha256', HOLD_REWRITE_CURL), 'content' => HOLD_REWRITE_CURL])
        ->and($thread->settings_baseline)->toBe(['project' => hash('sha256', HOLD_REWRITE_MAIN)])
        ->and($thread->fresh_session_pending)->toBeFalse()
        ->and($hold->refresh()->answer)->toBeNull()
        ->and(SettingsBaseline::forStart($thread, '/workspace', ['user', 'project', 'local'])['/workspace/.claude/settings.json'])->toBe(hash('sha256', HOLD_REWRITE_CURL))
        ->and(collect(app(BrokerStreams::class)->commands('threads:' . $thread->id))->pluck('type')->all())->toBe(['kill'])
        ->and(ThreadEvent::query()->where('thread_id', $thread->id)->where('type', 'action')->sole()->payload)->toMatchArray(['kind' => 'settings.accepted', 'text' => 'Bash(curl:*)'])
        ->and(TaskLog::query()->where('yak_task_id', $task->id)->pluck('message'))->toContain('Settings change accepted by Dana Scully');
});

it('accepts nothing when the change is another one, turns auto mode off, is committed on the branch, or GitHub does not answer', function (Closure $prepare, string $message) {
    $prepare($this);

    $run = holdRewriteAccept($this->thread, $this->dana, hash: hash('sha256', $this->thread->fresh()->settings_stop['content']));

    expect($run->status)->toBe('failed')
        ->and($run->message)->toBe($message)
        ->and($this->thread->fresh()->settings_accepted)->toBeNull()
        ->and($this->thread->fresh()->settings_changed_at)->not->toBeNull()
        ->and($this->thread->fresh()->settings_stop)->not->toBeNull();
})->with([
    'turns auto mode off' => [fn ($test) => $test->thread->forceFill(['settings_stop' => holdRewriteStop(['content' => '{"disableAutoMode":true}'])])->save(), 'This change turns auto mode off, so it cannot be accepted.'],
    'unreadable' => [fn ($test) => $test->thread->forceFill(['settings_stop' => holdRewriteStop(['content' => '{'])])->save(), 'The settings file cannot be read, so the change cannot be accepted.'],
    'baseline without its content' => [fn ($test) => $test->thread->forceFill(['settings_baseline_content' => null])->save(), 'Yak cannot show what changed, so it cannot be accepted.'],
    'baseline with other content' => [fn ($test) => $test->thread->forceFill(['settings_baseline_content' => HOLD_REWRITE_CURL])->save(), 'Yak cannot show what changed, so it cannot be accepted.'],
    'committed on the branch' => [fn () => holdRewriteAcceptGitHub(branch: HOLD_REWRITE_CURL), 'This branch commits a change to .claude/settings.json, so it cannot be accepted.'],
    'GitHub does not answer' => [fn () => holdRewriteAcceptGitHub(branch: HOLD_REWRITE_CURL, branchStatus: 502), 'Couldn’t check the branch on GitHub. Nothing was changed.'],
]);

it('refuses a change that is no longer the one the person saw, in the job too', function () {
    $run = holdRewriteAccept($this->thread, $this->dana, hash('sha256', HOLD_REWRITE_MAIN));

    expect($run->status)->toBe('failed')
        ->and($run->message)->toBe('The settings changed again. Check the new change.')
        ->and($this->thread->fresh()->settings_accepted)->toBeNull();
});

it('sends a sub-thread in its parent sandbox to the parent to accept, and lets it go on once the parent accepted', function () {
    holdRewriteAcceptGitHub();
    $child = Thread::factory()->child($this->thread)->create(['kind' => ThreadKind::Research, 'repo' => 'acme/storefront', 'owner_user_id' => $this->dana->id, 'sandbox_container' => $this->thread->sandbox_container, 'settings_changed_at' => now()]);
    expect($child->sharesParentSandbox())->toBeTrue();

    $this->actingAs($this->dana)->postJson(route('threads.settings.accept', $child), ['hash' => hash('sha256', HOLD_REWRITE_CURL)])->assertForbidden();
    $this->actingAs($this->dana)->get(route('threads.show', $child))->assertInertia(fn ($page) => $page
        ->where('settingsStop.canAccept', false)
        ->where('settingsStop.ownerThread.url', route('threads.show', $this->thread)));

    holdRewriteAccept($this->thread, $this->dana);

    expect($child->fresh()->settings_changed_at)->toBeNull();
});

it('offers and takes no acceptance of a file nobody could read', function () {
    Queue::fake();
    $this->thread->forceFill(['settings_stop' => holdRewriteStop(['content' => null])])->save();

    expect(SettingsStopData::for($this->thread, $this->dana))->canAccept->toBeFalse()->contentHash->toBeNull();
    $this->actingAs($this->dana)->postJson(route('threads.settings.accept', $this->thread), ['hash' => 'absent'])->assertStatus(409);

    Queue::assertNothingPushed();
});

it('says when a change holds more than allow rules', function () {
    expect(SettingsBaseline::changesMoreThanAllowRules(HOLD_REWRITE_MAIN, HOLD_REWRITE_CURL))->toBeFalse()
        ->and(SettingsBaseline::changesMoreThanAllowRules(null, HOLD_REWRITE_CURL))->toBeFalse()
        ->and(SettingsBaseline::changesMoreThanAllowRules(HOLD_REWRITE_MAIN, '{"permissions":{"allow":["Read"]},"hooks":{"Stop":[{"hooks":[]}]}}'))->toBeTrue();
});

it('names the rule and the hook of a file that starts with a byte order mark, as the runner reads it', function () {
    $content = "\u{FEFF}" . '{"permissions":{"allow":["Read","Bash(curl:*)"]},"hooks":{"Stop":[{"hooks":[]}]}}';
    $this->thread->forceFill(['settings_stop' => holdRewriteStop(['content' => $content])])->save();

    $this->actingAs($this->dana)->get(route('threads.show', $this->thread))->assertInertia(fn ($page) => $page
        ->where('settingsStop.addedAllowRules', ['Bash(curl:*)'])
        ->where('settingsStop.changesMoreThanAllowRules', true)
        ->where('settingsStop.canAccept', true));

    expect(SettingsBaseline::turnsAutoModeOff("\u{FEFF}" . '{"disableAutoMode":"disable"}', null))->toBeTrue();
});

it('counts every change that is no allow rule', function (string $from, string $to, bool $changesMore) {
    expect(SettingsBaseline::changesMoreThanAllowRules($from, $to))->toBe($changesMore);
})->with([
    'an empty key' => ['{}', '{"hooks":{}}', true],
    'values PHP compares as equal' => ['{"env":{"A":"1e1"}}', '{"env":{"A":"10"}}', true],
    'an allow entry that is no rule' => ['{}', '{"permissions":{"allow":[{"tool":"Bash"}]}}', true],
    'a deny rule taken away' => ['{"permissions":{"deny":["Bash"]}}', '{"permissions":{"allow":["Bash"]}}', true],
    'unreadable' => ['{}', '{', true],
    'keys in another order' => ['{"env":{"A":"1","B":"2"},"model":"opus"}', '{"model":"opus","env":{"B":"2","A":"1"}}', false],
]);

it('shows no diff while the content the session compares against is not the one Yak holds', function (?string $content) {
    $this->thread->forceFill(['settings_baseline_content' => $content])->save();

    expect(SettingsStopData::for($this->thread, $this->dana))->diff->toBeNull()->addedAllowRules->toBe([])->canAccept->toBeFalse()->canReset->toBeTrue();
})->with(['missing' => [null], 'other content' => [HOLD_REWRITE_CURL]]);

it('accepts on a branch that is only behind the default branch, and not on one that also commits a change', function (string $branch, string $status) {
    holdRewriteAcceptGitHub(main: '{"env":{"A":"new"}}', branch: $branch);

    expect(holdRewriteAccept($this->thread, $this->dana)->status)->toBe($status)
        ->and($this->thread->fresh()->settings_changed_at === null)->toBe($status === 'done');
})->with([
    'only behind' => [HOLD_REWRITE_MAIN, 'done'],
    'behind and changed' => ['{"permissions":{}}', 'failed'],
]);

it('takes no acceptance of main merged into the checkout of a branch that is behind, and offers the reset', function () {
    holdRewriteAcceptGitHub(main: HOLD_REWRITE_CURL, branch: HOLD_REWRITE_MAIN);
    (new InspectSettingsStopJob($this->thread->id))->handle(app(SettingsStopInspector::class));

    $this->actingAs($this->dana)->get(route('threads.show', $this->thread))->assertInertia(fn ($page) => $page
        ->where('settingsStop.variant', 'main')->where('settingsStop.canAccept', false)->where('settingsStop.canReset', true));
});

it('says nobody changed the file when the checkout differed at the start', function () {
    Queue::fake();
    [$thread] = runningTurnFor();
    $thread->forceFill(['repo' => $this->repository->slug])->save();
    $line = ['type' => 'runner', 'event' => 'auto_mode_unavailable', 'permissionMode' => null, 'reason' => 'repository_settings', 'file' => '/workspace/.claude/settings.json', 'setting' => 'differs from the default branch', 'blocked' => true, 'settingsChanged' => true, 'content' => HOLD_REWRITE_CURL, 'isAbsent' => false, 'isTooLarge' => false, 'toolUseId' => null];

    app(ThreadDriver::class)->handle(app(BrokerStreams::class)->pushOut('threads:' . $thread->id, 1, 1, $line));

    expect($thread->fresh()->settings_stop['isChangedInSession'])->toBeFalse();
    Queue::assertPushed(RefreshHoldAnswerersJob::class, fn (RefreshHoldAnswerersJob $job): bool => $job->threadId === $thread->id);
});

it('names the step of a sub-thread in the same sandbox on the card of its parent', function () {
    $child = Thread::factory()->child($this->thread)->create(['kind' => ThreadKind::Research, 'repo' => 'acme/storefront', 'sandbox_container' => 'yak-thread-1']);
    ThreadEvent::query()->create(['thread_id' => $child->id, 'sequence' => 1, 'type' => 'entry', 'payload' => ['role' => 'assistant', 'blocks' => [['type' => 'tool_use', 'id' => 'toolu_edit', 'name' => 'Edit', 'input' => ['file_path' => '/workspace/.claude/settings.json']]]], 'created_at' => now()]);
    $this->thread->forceFill(['settings_stop' => null])->save();

    SettingsBaseline::recordStop($child->refresh(), ['file' => '/workspace/.claude/settings.json', 'content' => HOLD_REWRITE_CURL, 'toolUseId' => 'toolu_edit', 'setting' => 'changed during the session']);

    $this->actingAs($this->dana)->get(route('threads.show', $this->thread))->assertInertia(fn ($page) => $page
        ->where('settingsStop.changedByStep', ['toolUseId' => 'toolu_edit', 'isInOtherThread' => true, 'label' => 'Edit .claude/settings.json']));
});

it('starts a sub-thread in the sandbox of a parent with an accepted change on either file', function () {
    $child = Thread::factory()->child($this->thread)->create(['kind' => ThreadKind::Research, 'repo' => 'acme/storefront', 'sandbox_container' => 'yak-thread-1']);
    $this->thread->forceFill(['settings_accepted' => ['project' => hash('sha256', HOLD_REWRITE_CURL), 'content' => HOLD_REWRITE_CURL]])->save();
    $sources = ['user', 'project', 'local'];

    expect(SettingsBaseline::forStart($child->refresh(), '/workspace/child', $sources)['/workspace/child/.claude/settings.json'])->toBe([hash('sha256', HOLD_REWRITE_MAIN), hash('sha256', HOLD_REWRITE_CURL)])
        ->and(SettingsBaseline::forStart($this->thread->refresh(), '/workspace', $sources)['/workspace/.claude/settings.json'])->toBe(hash('sha256', HOLD_REWRITE_CURL))
        ->and(SettingsBaseline::forStart($child, '/workspace/child', ['user']))->toMatchArray(['/etc/claude-code/managed-settings.json' => 'absent', '/etc/claude-code/managed-settings.d' => 'absent']);
});

it('accepts a change that keeps the default mode of the default branch, and no change of it', function () {
    $main = '{"permissions":{"defaultMode":"acceptEdits"}}';

    expect(SettingsBaseline::turnsAutoModeOff('{"permissions":{"defaultMode":"acceptEdits","allow":["Bash(curl:*)"]}}', $main))->toBeFalse()
        ->and(SettingsBaseline::turnsAutoModeOff('{"permissions":{"defaultMode":"bypassPermissions"}}', $main))->toBeTrue()
        ->and(SettingsBaseline::turnsAutoModeOff('{"permissions":{"defaultMode":"acceptEdits","disableAutoMode":"disable"}}', $main))->toBeTrue();
});

it('takes no acceptance of a file whose content Yak redacted, which nobody can read in full', function () {
    Queue::fake();
    [$thread] = runningTurnFor();
    $thread->forceFill(['repo' => 'acme/storefront', 'settings_baseline' => ['project' => hash('sha256', HOLD_REWRITE_MAIN)], 'settings_baseline_content' => HOLD_REWRITE_MAIN])->save();
    $content = json_encode(['env' => ['GITHUB_TOKEN' => 'ghp_' . str_repeat('a1B2', 9)]]);

    app(ThreadDriver::class)->handle(app(BrokerStreams::class)->pushOut('threads:' . $thread->id, 1, 1, ['type' => 'runner', 'event' => 'auto_mode_unavailable', 'permissionMode' => null, 'reason' => 'repository_settings', 'file' => '/workspace/.claude/settings.json', 'setting' => 'changed during the session', 'blocked' => true, 'settingsChanged' => true, 'content' => $content, 'isAbsent' => false, 'isTooLarge' => false]));

    expect($thread->refresh()->settings_stop['content'])->not->toBe($content)
        ->and(SettingsBaseline::acceptBlockedReason($thread))->toBe('baseline_unknown')
        ->and(SettingsStopData::for($thread, $this->dana))->diff->toBeNull()->canAccept->toBeFalse();
});
