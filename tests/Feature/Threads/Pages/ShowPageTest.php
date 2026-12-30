<?php

use App\Enums\TurnState;
use App\Http\Resources\ThreadAppNotesData;
use App\Http\Resources\ThreadPageData;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadDiff;
use App\Models\ThreadDiffRepository;
use App\Models\ThreadRepository;
use App\Models\ThreadShare;
use App\Models\ThreadView;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\ThreadPublishGuard;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

require_once __DIR__ . '/../Notes/NoteTestHelpers.php';

beforeEach(fn () => $this->withoutVite());

it('gives the header its diff totals, pull request and model labels', function () {
    $thread = Thread::factory()->create();
    $diff = ThreadDiff::factory()->create(['thread_id' => $thread->id, 'files_count' => 2, 'additions' => 30, 'deletions' => 5]);
    ThreadDiffRepository::factory()->create(['thread_diff_id' => $diff->id, 'files_count' => 1, 'additions' => 4, 'deletions' => 2]);
    ThreadDiffRepository::factory()->create(['thread_diff_id' => $diff->id, 'repo' => 'acme/scratch', 'is_throwaway' => true, 'files_count' => 3, 'additions' => 50, 'deletions' => 50]);
    ThreadRepository::factory()->create(['thread_id' => $thread->id, 'pull_request_url' => 'https://github.com/acme/app/pull/12', 'pull_request_number' => 12]);

    $this->actingAs(User::factory()->create())->get("/threads/{$thread->public_id}")->assertInertia(fn (Assert $page) => $page
        ->where('diffTotals', ['additions' => 34, 'deletions' => 7, 'filesCount' => 6])
        ->where('pullRequest', ['number' => 12, 'url' => 'https://github.com/acme/app/pull/12', 'state' => 'open'])
        ->where('brief', null)
        ->where('modelLabels.claude-sonnet-5-6', 'Sonnet 5.6')
        ->where('modelLabels.sonnet', 'Sonnet 5.6'));
});

it('gives a thread without a diff or pull request null header props', function () {
    $thread = Thread::factory()->create();

    $this->actingAs(User::factory()->create())->get("/threads/{$thread->public_id}")->assertInertia(fn (Assert $page) => $page
        ->where('diffTotals', null)
        ->where('pullRequest', null));
});

it('gives the pull request its stored state', function () {
    $states = [];

    foreach ([null, 'open', 'merged', 'closed'] as $stored) {
        $thread = Thread::factory()->create();
        ThreadRepository::factory()->create(['thread_id' => $thread->id, 'pull_request_url' => 'https://github.com/acme/app/pull/12', 'pull_request_number' => 12, 'pull_request_state' => $stored]);
        $states[] = ThreadPageData::webPullRequest($thread)['state'];
    }

    expect($states)->toBe(['open', 'open', 'merged', 'closed']);
});

it('says a pull request would be empty only by a diff that is as new as the last turn', function () {
    $viewer = User::factory()->create();
    $isEmpty = function (?int $files, bool $hasThrowaway = false, ?TurnState $lastTurn = null, int $capturedAfterSeconds = 0) use ($viewer): bool {
        $thread = Thread::factory()->create();
        $diff = $files === null ? null : ThreadDiff::factory()->create(['thread_id' => $thread->id, 'files_count' => $files, 'additions' => 0, 'deletions' => 0, 'captured_at' => now()->subMinute()->addSeconds($capturedAfterSeconds)]);

        if ($hasThrowaway) {
            ThreadDiffRepository::factory()->create(['thread_diff_id' => $diff->id, 'is_throwaway' => true, 'files_count' => 3]);
        }

        if ($lastTurn !== null) {
            TaskRun::factory()->create(['yak_task_id' => YakTask::factory()->create(['thread_id' => $thread->id])->id, 'thread_id' => $thread->id, 'turn_state' => $lastTurn, 'finished_at' => $lastTurn === TurnState::Running ? null : now()->subMinute()]);
        }

        return ThreadPageData::build($thread, $viewer)['thread']['hasNothingToPublish'] ?? false;
    };

    expect([
        'no diff yet' => $isEmpty(null),
        'an empty diff' => $isEmpty(0),
        'only throwaway files' => $isEmpty(0, true),
        'a change without lines' => $isEmpty(1),
        'the last turn is not stored yet' => $isEmpty(0, false, TurnState::Completed, -30),
        'the last turn failed and was not stored' => $isEmpty(0, false, TurnState::Failed, -30),
        'stored in the second the turn ended' => $isEmpty(0, false, TurnState::Completed),
        'stored after the last turn' => $isEmpty(0, false, TurnState::Completed, 5),
        'a new turn still runs' => $isEmpty(0, false, TurnState::Running, -30),
    ])->toBe([
        'no diff yet' => false,
        'an empty diff' => true,
        'only throwaway files' => true,
        'a change without lines' => false,
        'the last turn is not stored yet' => false,
        'the last turn failed and was not stored' => false,
        'stored in the second the turn ended' => true,
        'stored after the last turn' => true,
        'a new turn still runs' => true,
    ]);
});

it('keeps the button of a private main thread whose sub-thread has commits that wait for the owner', function () {
    $owner = User::factory()->create();
    $thread = Thread::factory()->private($owner)->create();
    Thread::factory()->child($thread)->create(['unpushed_commits_error' => ThreadPublishGuard::HELD_MESSAGE]);
    ThreadDiff::factory()->create(['thread_id' => $thread->id, 'files_count' => 0, 'additions' => 0, 'deletions' => 0]);

    expect(ThreadPageData::build($thread, $owner)['thread'])->not->toHaveKey('hasNothingToPublish');
});

it('gives a sub-thread its brief', function () {
    $child = Thread::factory()->child()->create(['brief' => 'Build the client.', 'model' => 'sonnet', 'branch' => 'yak/p/child']);

    $this->actingAs(User::factory()->create())->get("/threads/{$child->public_id}")->assertInertia(fn (Assert $page) => $page
        ->where('brief.text', 'Build the client.')
        ->where('brief.kind', 'implement')
        ->where('brief.model', 'sonnet')
        ->where('brief.branch', 'yak/p/child')
        ->where('brief.startedAt', $child->created_at->toIso8601String()));
});

it('gives a paused sandbox its asleep preview with the awake limits', function () {
    config(['yak.deployments.hostname_suffix' => 'yak.example.com']);
    $thread = Thread::factory()->paused()->create();

    $this->actingAs(User::factory()->create())->get("/threads/{$thread->public_id}")->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('Threads/Show')
        ->where('thread.preview.state', 'sandbox_asleep')
        ->has('thread.preview.targets', 1)
        ->where('thread.preview.targets.0.threadId', $thread->public_id)
        ->where('thread.preview.safariFallback', true)
        ->has('thread.preview.apps', 1)
        ->where('thread.preview.apps.0.isDefault', true)
        ->where('thread.preview.awakeCap', 8)
        ->where('thread.preview.personAwakeCap', 4));
});

it('says whether a stopped or destroyed sandbox can be opened or restored', function () {
    config(['yak.deployments.hostname_suffix' => 'yak.example.com']);
    $viewer = User::factory()->create();
    $preview = function (Thread $thread) use ($viewer): array {
        $preview = ThreadPageData::build($thread, $viewer)['thread']['preview'];

        return [$preview['state'], $preview['url'] !== null, $preview['canRestore']];
    };

    expect($preview(Thread::factory()->stopped()->create()))->toBe(['sandbox_asleep', true, false])
        ->and($preview(Thread::factory()->destroyed()->create()))->toBe(['destroyed', false, true]);
});

it('tells each viewer about ownership, sharing and the publish warning', function () {
    [$owner, $guest] = User::factory()->count(2)->create();
    $private = Thread::factory()->private($owner)->create();
    ThreadShare::factory()->create(['thread_id' => $private->id, 'user_id' => $guest->id]);
    ThreadShare::factory()->create(['thread_id' => $private->id]);
    $device = Thread::factory()->ownedByDevice()->create();
    $facts = function (Thread $thread, User $viewer): array {
        $page = ThreadPageData::build($thread, $viewer);

        return [$page['thread']['isOwner'], $page['thread']['sharedWithCount'], $page['publishWarning'], $page['canDrive'], $page['thread']['startedOnDevice']];
    };

    expect($facts($private, $owner))->toBe([true, 2, true, true, false])
        ->and($facts($private, $guest))->toBe([false, 0, true, true, false])
        ->and($facts($private, User::factory()->create()))->toBe([false, 0, true, false, false])
        ->and($facts($device, $guest))->toBe([false, 0, false, true, true]);
});

function appNotesQueries(Thread $thread): int
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    ThreadAppNotesData::for($thread);
    DB::disableQueryLog();

    return count(DB::getQueryLog());
}

it('adds no app notes prop and no query while the setting is off', function () {
    config(['yak.threads.app_notes' => false]);
    $thread = Thread::factory()->create();

    $this->actingAs(User::factory()->create())->get(route('threads.show', $thread))->assertInertia(fn (Assert $page) => $page->missing('appNotes'));

    expect(appNotesQueries($thread))->toBe(0)
        ->and(ThreadAppNotesData::for($thread))->toBeNull();
});

it('builds the app notes prop in one query and says whether the repository allows the rewrite', function () {
    config(['yak.threads.app_notes' => true]);
    $thread = Thread::factory()->create(['repo' => 'acme/widgets']);
    $repository = Repository::factory()->create(['slug' => 'acme/widgets']);
    Thread::factory()->child($thread)->create();

    expect(ThreadAppNotesData::for($thread))->toBe(['policyRewrite' => false, 'repositorySlug' => 'acme/widgets'])
        ->and(appNotesQueries($thread))->toBe(1);

    $repository->update(['preview_notes_policy_rewrite_enabled' => true]);

    $this->actingAs(User::factory()->create())->get(route('threads.show', $thread))->assertInertia(fn (Assert $page) => $page
        ->where('appNotes', ['policyRewrite' => true, 'repositorySlug' => 'acme/widgets']));
});

it('names no repository for app notes when the thread has none', function () {
    config(['yak.threads.app_notes' => true]);

    expect(ThreadAppNotesData::for(Thread::factory()->create(['repo' => 'unknown'])))->toBe(['policyRewrite' => false, 'repositorySlug' => null]);
});

it('authorises the presence channel of a thread without shared work with one query', function () {
    config([
        'broadcasting.default' => 'reverb',
        'broadcasting.connections.reverb.key' => 'test-key',
        'broadcasting.connections.reverb.secret' => 'test-secret',
        'broadcasting.connections.reverb.app_id' => 'test-app',
    ]);
    Broadcast::purge();
    require base_path('routes/channels.php');
    $thread = Thread::factory()->create();
    $this->actingAs(User::factory()->create());

    DB::flushQueryLog();
    DB::enableQueryLog();
    $this->postJson('/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => 'presence-thread-presence.' . $thread->public_id])->assertOk();
    DB::disableQueryLog();

    expect(DB::getQueryLog())->toHaveCount(1);
});

it('sends the thread page exactly these props', function () {
    $thread = Thread::factory()->create();

    $this->actingAs(User::factory()->create())->get(route('threads.show', $thread))->assertOk()->assertInertia(function (Assert $page): void {
        expect(array_keys($page->toArray()['props']))->toEqualCanonicalizing([
            'errors', 'auth', 'flash', 'embed', 'hasAsk', 'threadList', 'nav', 'operationsPanel', 'setup', 'version', 'yakUpdate', 'docs',
            'emailToYakAddress', 'attachmentLimits', 'thread', 'hasFailed', 'isPausedForUpdate', 'accessRequests', 'actionRuns', 'allowances',
            'endedAllowances', 'holds', 'canDrive', 'diffTotals', 'pullRequest', 'brief', 'publishWarning', 'teleport', 'capacity', 'isLegacy',
            'legacyAnswers', 'messages', 'localTurnStints', 'localTurns', 'walkthrough', 'earlierWalkthroughs', 'sharedFiles', 'composer',
            'notice', 'modelLabels', 'stackParent', 'question', 'milestones', 'researchReport', 'reviews', 'request', 'progress', 'publicReview',
            'runDetails', 'repositoryQuestion', 'earlyWarning', 'coOwner', 'stopped', 'actions', 'card', 'ciChecks', 'turnAnchors',
            'userActionRuns', 'isExpiredCoOwnerStop', 'queuedMessages', 'queue', 'runs', 'recap', 'repositoryAccess', 'agents',
            'slashCommands', 'openLog', 'board', 'steps', 'checklist', 'openQuestions', 'waitingForPlace', 'sendRun', 'settingsStop',
            'claudeWait', 'closedInfo', 'connectionRequests', 'secretRequests', 'secrets', 'automationCard', 'listTab', 'lastReadSequence', 'familyPullRequests', 'reviewPages',
            'familyLinearIssues', 'linearIssueCheck', 'isWithoutRepository', 'project',
        ]);
    });
});

it('stores nothing when a person opens a shared file alone', function () {
    [$thread, $priya, $file] = sharedFileNotesWorld();
    $this->actingAs($priya);
    $counts = fn (): array => array_map(fn (string $table): int => DB::table($table)->count(), ['thread_events', 'thread_notes', 'pending_steering_messages', 'thread_turn_messages']);
    $before = $counts();

    $this->get(route('threads.show', $thread))->assertOk();
    $this->getJson(route('threads.notes.index', $thread))->assertOk();
    $this->get("/files/{$file->public_id}/raw?notes=1")->assertOk();

    expect($counts())->toBe($before);
});

it('keeps one view per person and thread and links it to both', function () {
    $view = ThreadView::factory()->create();

    expect($view->user->id)->toBe($view->user_id)
        ->and($view->thread->id)->toBe($view->thread_id)
        ->and(fn () => ThreadView::factory()->create(['user_id' => $view->user_id, 'thread_id' => $view->thread_id]))->toThrow(UniqueConstraintViolationException::class);
});
