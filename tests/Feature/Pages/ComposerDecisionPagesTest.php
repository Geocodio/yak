<?php

use App\Models\Thread;
use App\Models\ThreadDecision;
use App\Models\User;
use App\Services\Threads\Contracts\BrokerStreams;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\FakeBrokerStreams;
use App\Services\Threads\FakeSandboxManager;
use Illuminate\Support\Facades\DB;
use Tests\Support\SavedPage;

require_once __DIR__ . '/../../Support/DecisionHelpers.php';
require_once __DIR__ . '/../../Support/RecapHelpers.php';

/*
 * The thread pages where two requests clash and the team decides. Sam is the one who looks at the page.
 * UPDATE_PAGE_FIXTURES=1 saves them again.
 */
beforeEach(function (): void {
    SavedPage::start();
    app()->singleton(BrokerStreams::class, FakeBrokerStreams::class);
    app()->singleton(SandboxManager::class, FakeSandboxManager::class);
    // The helper worlds name their people themselves; the saved pages use the neutral names, also inside stored texts.
    User::creating(function (User $user): void {
        $user->name = ['Priya Nair' => 'Priya Shah', 'Jonas Lund' => 'Jane Cooper', 'Sam Example' => 'Sam Lee'][$user->name] ?? $user->name;
        $user->email = str($user->name)->slug('.') . '@example.com';
    });
});

/** Gives the tasks and the thread of the helper worlds their fixed address. */
function neutralAddresses(Thread $thread): void
{
    // A task keeps the same address and origin in every run, so the saved page has one shape.
    DB::table('tasks')->orderBy('id')->get()->each(fn (object $task) => DB::table('tasks')->where('id', $task->id)->update(['public_id' => 'task' . str_pad((string) $task->id, 4, '0', STR_PAD_LEFT), 'source' => 'manual', 'external_url' => null]));
    DB::table('threads')->where('id', $thread->id)->update(['public_id' => 'thread01', 'title' => 'Group the deal board', 'repo' => 'acme/app']);
}

/** Saves the thread page as Sam sees it. */
function saveAsSam(string $name, Thread $thread, User $sam): void
{
    neutralAddresses($thread);
    test()->actingAs($sam->refresh());
    SavedPage::thread($name, $thread->refresh());
}

it('saves a waiting request, the decision raised on it, and the answer of Sam', function (): void {
    [$thread, , , $sam] = decisionWorld(isRunning: false);
    saveAsSam('thread/decisions/held', $thread, $sam);

    raiseByHand($thread, $sam, heldDecisionRequest($thread))->assertOk();
    saveAsSam('thread/decisions/open', $thread, $sam);

    chooseDecision($thread, $sam, ThreadDecision::query()->sole(), 'second')->assertOk();
    saveAsSam('thread/decisions/decided', $thread, $sam);
});

it('saves a decision about a shared file, its build of both variants, and a build that wrote one of them', function (): void {
    [$thread, , , $sam, $decision, $raising] = openSharedFileDecision();
    saveAsSam('thread/decisions/shared-file', $thread, $sam);

    chooseDecision($thread, $sam, $decision, 'both')->assertOk();
    saveAsSam('thread/decisions/building', $thread, $sam);

    $build = runsAfter($thread, $raising)[0];
    collectVariants($thread, $build, ['board.variant-a.html']);
    test()->actingAs($sam);
    finishRecapTurn($thread, $build, 'Built one.');
    saveAsSam('thread/decisions/built-one', $thread, $sam);
});

it('saves a decision with both variants built, and the same after Sam picked one', function (): void {
    [$thread, , , $sam, $decision] = decisionWithVariants();
    saveAsSam('thread/decisions/variants', $thread, $sam);

    pickVariant($thread, $sam, $decision, 'b')->assertOk();
    saveAsSam('thread/decisions/picked', $thread, $sam);
});

it('saves the thread that Alex returns to while the variants wait for a pick', function (): void {
    [$thread, , , $sam] = decisionWithVariants();
    $alex = User::factory()->create(['name' => 'Alex Morgan']);
    recapSeen($thread, $alex);
    test()->travel(2)->minutes();
    recapComment($thread, $sam, 'Looking at both now.');

    neutralAddresses($thread);
    test()->actingAs($alex->refresh());
    SavedPage::thread('thread/decisions/recap', $thread->refresh());
});
