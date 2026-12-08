<?php

use App\Enums\ThreadVisibility;
use App\Models\Artifact;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadEvent;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use Illuminate\Support\Facades\Storage;

function threadWithSharedFiles(ThreadVisibility $visibility): array
{
    Storage::fake('artifacts');
    $user = User::factory()->create();
    $thread = Thread::factory()->create(['visibility' => $visibility, 'owner_user_id' => $user->id]);
    $task = YakTask::factory()->create(['thread_id' => $thread->id]);
    $report = Artifact::factory()->shared('research-report.html')->create(['yak_task_id' => $task->id, 'size_bytes' => 212_000]);
    $chart = Artifact::factory()->shared('latency.png')->create(['yak_task_id' => $task->id]);
    $csv = Artifact::factory()->shared('results.csv')->create(['yak_task_id' => $task->id]);

    return [$user, $thread, $report, $chart, $csv];
}

it('shows the shared files card with an action per file type', function () {
    [$user, $thread] = threadWithSharedFiles(ThreadVisibility::Team);
    $this->actingAs($user);

    visit(route('threads.show', $thread))
        ->assertPresent('[data-testid="thread-shared-files"]')
        ->assertSeeIn('[data-testid="thread-shared-files"]', '3 shared files')
        ->assertSeeIn('[data-testid="shared-file-row"][data-file-name="research-report.html"]', 'Open')
        ->assertSeeIn('[data-testid="shared-file-row"][data-file-name="latency.png"]', 'View')
        ->assertPresent('[data-testid="shared-file-row"][data-file-name="latency.png"] [data-testid="shared-file-thumb"]')
        ->assertSeeIn('[data-testid="shared-file-row"][data-file-name="results.csv"]', 'Download')
        ->assertMissing('[data-testid="shared-file-team-badge"]')
        ->assertNoJavaScriptErrors();
});

it('lists the files in the Overview rail, newest first, with the Team badge', function () {
    [$user, $thread, $report] = threadWithSharedFiles(ThreadVisibility::Team);
    $report->update(['shared_with_team' => true]);
    $this->actingAs($user);

    visit(route('threads.show', $thread))
        ->assertSeeIn('[data-testid="overview-shared-files"]', 'Files')
        ->assertSeeIn('[data-testid="rail-shared-files-count"]', '3')
        ->assertScript("[...document.querySelectorAll('[data-testid=\"rail-shared-file-name\"]')].map(el => el.textContent).join(',')", 'results.csv,latency.png,research-report.html')
        ->assertPresent('[data-testid="rail-shared-file"][data-file-name="research-report.html"] [data-testid="shared-file-team-badge"]')
        ->assertNoJavaScriptErrors();
});

it('hides the rail section and the card when the thread has no shared files', function () {
    $user = User::factory()->create();
    $thread = Thread::factory()->create();
    $this->actingAs($user);

    visit(route('threads.show', $thread))
        ->assertMissing('[data-testid="overview-shared-files"]')
        ->assertMissing('[data-testid="thread-shared-files"]');
});

it('asks before sharing a file from a private thread and then marks it Team', function () {
    [$user, $thread, $report] = threadWithSharedFiles(ThreadVisibility::Private);
    $this->actingAs($user);
    $row = '[data-testid="shared-file-row"][data-file-name="research-report.html"]';

    visit(route('threads.show', $thread))
        ->click("{$row} [data-testid=\"shared-file-share\"]")
        ->assertPresent('[data-testid="shared-file-share-dialog"]')
        ->click('[data-testid="shared-file-team-toggle"]')
        ->assertSeeIn('[data-testid="shared-file-confirm"]', 'Share this file with the team?')
        ->assertSeeIn('[data-testid="shared-file-confirm"]', 'This thread is private.')
        ->click('[data-testid="shared-file-confirm-share"]')
        ->assertPresent("{$row} [data-testid=\"shared-file-team-badge\"]")
        ->assertNoJavaScriptErrors();

    expect($report->fresh()->shared_with_team)->toBeTrue();
});

it('cancels the confirm without sharing', function () {
    [$user, $thread, $report] = threadWithSharedFiles(ThreadVisibility::Private);
    $this->actingAs($user);

    visit(route('threads.show', $thread))
        ->click('[data-testid="shared-file-row"][data-file-name="research-report.html"] [data-testid="shared-file-share"]')
        ->click('[data-testid="shared-file-team-toggle"]')
        ->click('[data-testid="shared-file-confirm-cancel"]')
        ->assertMissing('[data-testid="shared-file-confirm"]');

    expect($report->fresh()->shared_with_team)->toBeFalse();
});

it('shares at once on a team thread with no confirm', function () {
    [$user, $thread, $report] = threadWithSharedFiles(ThreadVisibility::Team);
    $this->actingAs($user);
    $row = '[data-testid="shared-file-row"][data-file-name="research-report.html"]';

    visit(route('threads.show', $thread))
        ->click("{$row} [data-testid=\"shared-file-share\"]")
        ->click('[data-testid="shared-file-team-toggle"]')
        ->assertMissing('[data-testid="shared-file-confirm"]')
        ->assertSeeIn('[data-testid="shared-file-share-dialog"]', 'Anyone signed in to Yak can open this file.');

    expect($report->fresh()->shared_with_team)->toBeTrue();
});

it('shows who asked for a shared file in a shared thread', function (string $theme) {
    Storage::fake('artifacts');
    [$jonas, $priya] = [User::factory()->create(['name' => 'Jonas Lund']), User::factory()->create(['name' => 'Priya Nair'])];
    $thread = Thread::factory()->create(['visibility' => ThreadVisibility::Team, 'owner_user_id' => $jonas->id, 'shared_work_started_at' => now()->subHour()]);
    $task = YakTask::factory()->create(['thread_id' => $thread->id]);
    $runs = [];

    foreach ([[1, $jonas], [4, $priya]] as [$sequence, $requester]) {
        $runs[] = $run = TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id, 'turn_state' => 'completed', 'started_at' => now()]);
        ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'author_user_id' => $requester->id, 'author_name' => $requester->name]);
        ThreadEvent::factory()->create(['thread_id' => $thread->id, 'sequence' => $sequence, 'type' => 'turn', 'payload' => ['turnId' => $run->id, 'state' => 'running']]);
        ThreadEvent::factory()->create(['thread_id' => $thread->id, 'sequence' => $sequence + 1, 'type' => 'entry', 'payload' => ['role' => 'assistant', 'messageId' => "m{$sequence}", 'blocks' => [['type' => 'text', 'text' => 'Done.', 'html' => '<p>Done.</p>']]]]);
    }

    $thread->forceFill(['event_sequence' => 5])->save();
    $report = Artifact::factory()->shared('research-report.html')->create(['yak_task_id' => $task->id, 'anchor_sequence' => 2, 'task_run_id' => $runs[0]->id, 'created_at' => now()->subHours(2)]);
    $report->versions()->create(['version' => 2, 'content_hash' => 'two', 'anchor_sequence' => 5, 'task_run_id' => $runs[1]->id]);
    $this->actingAs($jonas);

    $pending = visit(route('threads.show', $thread));

    ($theme === 'dark' ? $pending->inDarkMode() : $pending->inLightMode())->resize(1280, 900)->wait(1)
        ->assertScript("[...document.querySelectorAll('[data-testid=\"thread-shared-files\"] [data-testid=\"shared-file-asked-by\"]')].map(el => el.textContent.trim()).join('|')", 'JLasked by Jonas|PNasked by Priya')
        ->assertScript("document.querySelector('[data-testid=\"rail-shared-file-asked-by\"]').textContent.trim()", 'PNasked by Priya')
        ->assertScript("[...document.querySelectorAll('[data-testid=\"rail-shared-file-version\"]')].map(el => el.dataset.version).join(',')", '2,1')
        ->assertScript("document.querySelector('[data-testid=\"overview-shared-files\"]').scrollIntoView({ block: 'center' }) ?? true", true)
        ->screenshot(filename: "step-11-rail-versions-{$theme}")
        ->assertScript("document.querySelector('[data-testid=\"rail-shared-file-version\"][data-version=\"1\"]').textContent.includes('Before others joined')", true)
        ->screenshot(filename: 'task-8-shared-files')
        ->resize(375, 667)->wait(0.5)
        ->assertScript("[...document.querySelectorAll('[data-testid=\"thread-shared-files\"] .bg-panel-2')].every(el => el.scrollWidth <= el.clientWidth)", true)
        ->assertNoJavaScriptErrors();
})->with(['light', 'dark']);

it('labels a rail version from before others joined and lists no versions for one person', function () {
    Storage::fake('artifacts');
    $jonas = User::factory()->create(['name' => 'Jonas Lund']);
    $thread = Thread::factory()->create(['visibility' => ThreadVisibility::Team, 'owner_user_id' => $jonas->id, 'shared_work_started_at' => now()->subMinutes(10)]);
    $task = YakTask::factory()->create(['thread_id' => $thread->id]);
    Artifact::factory()->shared('before.html')->create(['yak_task_id' => $task->id, 'created_at' => now()->subHour()]);
    $this->actingAs($jonas);

    visit(route('threads.show', $thread))->wait(1)
        ->assertScript("document.querySelector('[data-testid=\"rail-shared-file-before-joined\"]').textContent", 'Before others joined')
        ->assertNoJavaScriptErrors();

    $alone = Thread::factory()->create(['visibility' => ThreadVisibility::Team, 'owner_user_id' => $jonas->id, 'shared_work_started_at' => null]);
    Artifact::factory()->shared('solo.html')->create(['yak_task_id' => YakTask::factory()->create(['thread_id' => $alone->id])->id]);

    visit(route('threads.show', $alone))->wait(1)
        ->assertPresent('[data-testid="rail-shared-file"]')
        ->assertMissing('[data-testid="rail-shared-file-versions"]');
});
