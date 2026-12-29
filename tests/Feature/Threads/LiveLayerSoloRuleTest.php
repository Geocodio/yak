<?php

use App\Models\Thread;
use App\Models\User;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;

require_once __DIR__ . '/Notes/NoteTestHelpers.php';

beforeEach(function () {
    config([
        'broadcasting.default' => 'reverb',
        'broadcasting.connections.reverb.key' => 'test-key',
        'broadcasting.connections.reverb.secret' => 'test-secret',
        'broadcasting.connections.reverb.app_id' => 'test-app',
    ]);
    Broadcast::purge();
    require base_path('routes/channels.php');
});

it('authorises the presence channel of a thread without shared work with one query', function () {
    $thread = Thread::factory()->create();
    $this->actingAs(User::factory()->create());

    DB::flushQueryLog();
    DB::enableQueryLog();
    $this->postJson('/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => 'presence-thread-presence.' . $thread->public_id])->assertOk();
    $queries = DB::getQueryLog();
    DB::disableQueryLog();

    expect($queries)->toHaveCount(1);
});

it('renders the thread page with the same props as before the live layer', function () {
    [$thread, $priya] = sharedFileNotesWorld();
    $this->actingAs($priya);
    $keys = [];

    $this->get(route('threads.show', $thread))->assertOk()->assertInertia(function (AssertableInertia $page) use (&$keys): void {
        $keys = array_keys($page->toArray()['props']);
    });

    expect(array_values(array_filter($keys, fn (string $key): bool => str_starts_with(strtolower($key), 'live'))))->toBe([])
        ->and($keys)->toEqualCanonicalizing([
            'errors',
            'auth',
            'flash',
            'embed',
            'hasAsk',
            'threadList',
            'nav',
            'operationsPanel',
            'setup',
            'version',
            'yakUpdate',
            'docs',
            'emailToYakAddress',
            'attachmentLimits',
            'thread',
            'hasFailed',
            'isPausedForUpdate',
            'accessRequests',
            'actionRuns',
            'allowances',
            'endedAllowances',
            'holds',
            'canDrive',
            'diffTotals',
            'pullRequest',
            'brief',
            'publishWarning',
            'teleport',
            'capacity',
            'isLegacy',
            'legacyAnswers',
            'messages',
            'localTurnStints',
            'localTurns',
            'walkthrough',
            'earlierWalkthroughs',
            'sharedFiles',
            'composer',
            'notice',
            'modelLabels',
            'stackParent',
            'question',
            'milestones',
            'researchReport',
            'reviews',
            'request',
            'progress',
            'publicReview',
            'runDetails',
            'repositoryQuestion',
            'earlyWarning',
            'coOwner',
            'stopped',
            'actions',
            'card',
            'ciChecks',
            'turnAnchors',
            'userActionRuns',
            'isExpiredCoOwnerStop',
            'queuedMessages',
            'queue',
            'runs',
            'recap',
            'repositoryAccess',
            'agents',
            'slashCommands',
            'openLog',
            'board',
            'steps',
            'checklist',
            'openQuestions',
            'waitingForPlace',
            'secretRequests',
            'secrets',
            'sendRun',
            'settingsStop',
            'claudeWait',
            'closedInfo',
            'connectionRequests',
            'automationCard',
            'listTab',
            'lastReadSequence',
            'familyPullRequests',
            'familyLinearIssues',
            'linearIssueCheck',
            'isWithoutRepository',
        ]);
});

it('stores nothing when a person opens a shared file alone', function () {
    [$thread, $priya, $file] = sharedFileNotesWorld();
    $this->actingAs($priya);
    $tables = ['thread_events', 'thread_notes', 'pending_steering_messages', 'thread_turn_messages'];
    $counts = fn (): array => array_map(fn (string $table): int => DB::table($table)->count(), $tables);
    $before = $counts();

    $this->get(route('threads.show', $thread))->assertOk();
    $this->getJson(route('threads.notes.index', $thread))->assertOk();
    $this->get("/files/{$file->public_id}/raw?notes=1")->assertOk();

    expect($counts())->toBe($before);
});
