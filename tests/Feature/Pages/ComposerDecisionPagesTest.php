<?php

use App\Models\Thread;
use App\Models\ThreadDecision;
use App\Models\User;
use App\Services\Threads\Contracts\BrokerStreams;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\FakeBrokerStreams;
use App\Services\Threads\FakeSandboxManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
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
});

/** Gives the people of the helper worlds the neutral names of the saved pages, and the thread its fixed address. */
function neutralNames(Thread $thread): void
{
    $names = ['Priya Nair' => 'Priya Shah', 'Jonas Lund' => 'Jane Cooper', 'Sam Example' => 'Sam Lee', 'Jonas' => 'Jane', '"initials":"PN"' => '"initials":"PS"', '"initials":"JL"' => '"initials":"JC"', '"initials":"SE"' => '"initials":"SL"'];

    // Names are kept in the users and again inside the texts and payloads that the helper worlds wrote.
    foreach (Schema::getTables(Schema::getCurrentSchemaListing()) as ['name' => $table]) {
        foreach (Schema::getColumns($table) as ['name' => $column, 'type_name' => $type]) {
            if (! in_array($type, ['varchar', 'text', 'mediumtext', 'longtext', 'json'], true)) {
                continue;
            }

            foreach ($names as $old => $new) {
                DB::table($table)->where($column, 'like', "%{$old}%")->update([$column => DB::raw('replace(' . DB::getQueryGrammar()->wrap($column) . ', ' . DB::getPdo()->quote($old) . ', ' . DB::getPdo()->quote($new) . ')')]);
            }
        }
    }

    DB::table('users')->orderBy('id')->get()->each(fn (object $user) => DB::table('users')->where('id', $user->id)->update(['email' => str($user->name)->slug('.') . '@example.com']));
    // A task keeps the same address and origin in every run, so the saved page has one shape.
    DB::table('tasks')->orderBy('id')->get()->each(fn (object $task) => DB::table('tasks')->where('id', $task->id)->update(['public_id' => 'task' . str_pad((string) $task->id, 4, '0', STR_PAD_LEFT), 'source' => 'manual', 'external_url' => null]));
    DB::table('threads')->where('id', $thread->id)->update(['public_id' => 'thread01', 'title' => 'Group the deal board', 'repo' => 'acme/app']);
}

/** Saves the thread page as Sam sees it. */
function saveAsSam(string $name, Thread $thread, User $sam): void
{
    neutralNames($thread);
    test()->actingAs($sam->refresh());
    SavedPage::thread($name, $thread->refresh());
}

it('saves a thread with a request that waits, for a thread of several people', function (): void {
    [$thread, , , $sam] = decisionWorld(isRunning: false);

    saveAsSam('thread/decisions/held', $thread, $sam);
});

it('saves a decision that is open for the team', function (): void {
    [$thread, , , $sam] = decisionWorld(isRunning: false);
    raiseByHand($thread, $sam, heldDecisionRequest($thread))->assertOk();

    saveAsSam('thread/decisions/open', $thread, $sam);
});

it('saves a decision that Sam answered', function (): void {
    [$thread, , , $sam] = decisionWorld(isRunning: false);
    raiseByHand($thread, $sam, heldDecisionRequest($thread))->assertOk();
    chooseDecision($thread, $sam, ThreadDecision::query()->sole(), 'second')->assertOk();

    saveAsSam('thread/decisions/decided', $thread, $sam);
});

it('saves a decision about a shared file, where Build both is offered', function (): void {
    [$thread, , , $sam] = openSharedFileDecision();

    saveAsSam('thread/decisions/shared-file', $thread, $sam);
});

it('saves a decision whose variants are still being built', function (): void {
    [$thread, , , $sam, $decision] = openSharedFileDecision();
    chooseDecision($thread, $sam, $decision, 'both')->assertOk();

    saveAsSam('thread/decisions/building', $thread, $sam);
});

it('saves a decision whose build wrote one of two variants', function (): void {
    [$thread, , , $sam, $decision, $raising] = openSharedFileDecision();
    chooseDecision($thread, $sam, $decision, 'both')->assertOk();
    $build = runsAfter($thread, $raising)[0];
    collectVariants($thread, $build, ['board.variant-a.html']);
    test()->actingAs($sam);
    finishRecapTurn($thread, $build, 'Built one.');

    saveAsSam('thread/decisions/built-one', $thread, $sam);
});

it('saves a decision with both variants built', function (): void {
    [$thread, , , $sam] = decisionWithVariants();

    saveAsSam('thread/decisions/variants', $thread, $sam);
});

it('saves a decision that Sam settled with a pick', function (): void {
    [$thread, , , $sam, $decision] = decisionWithVariants();
    pickVariant($thread, $sam, $decision, 'b')->assertOk();

    saveAsSam('thread/decisions/picked', $thread, $sam);
});

it('saves the thread that Alex returns to while the variants wait for a pick', function (): void {
    [$thread, , , $sam] = decisionWithVariants();
    $alex = User::factory()->create(['name' => 'Alex Morgan']);
    recapSeen($thread, $alex);
    test()->travel(2)->minutes();
    recapComment($thread, $sam, 'Looking at both now.');

    neutralNames($thread);
    test()->actingAs($alex->refresh());
    SavedPage::thread('thread/decisions/recap', $thread->refresh());
});
