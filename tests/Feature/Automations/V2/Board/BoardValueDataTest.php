<?php

use App\Http\Resources\AutomationBoard\BoardValueData;
use App\Models\Automation;
use App\Models\AutomationRun;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\ThreadShare;
use App\Models\User;
use Illuminate\Support\Facades\DB;

function startedPullRequest(AutomationRun $run, int $number, string $closedAt, ?Thread $thread = null): void
{
    $thread ??= Thread::factory()->create(['started_by_run_id' => $run->id]);
    ThreadRepository::factory()->withPullRequest($number, 'merged')->create(['thread_id' => $thread->id, 'created_at' => $closedAt, 'pull_request_closed_at' => $closedAt]);
}

it('draws the newest 60 pull requests in time order', function (): void {
    $viewer = User::factory()->create();
    $run = AutomationRun::factory()->create();

    foreach (range(1, 65) as $number) {
        startedPullRequest($run, $number, now()->subDays(100)->addDays($number)->toDateTimeString());
    }

    $numbers = array_column(BoardValueData::value($run->automation, $viewer)['markers'], 'number');

    expect($numbers)->toBe(range(6, 65));
});

it('keeps the markers to threads the viewer may see, with a constant number of queries', function (): void {
    $viewer = User::factory()->create();
    $run = AutomationRun::factory()->create();
    startedPullRequest($run, 1, now()->subDays(5)->toDateTimeString());
    startedPullRequest($run, 2, now()->subDays(4)->toDateTimeString(), Thread::factory()->private(User::factory()->create())->create(['started_by_run_id' => $run->id]));
    $shared = Thread::factory()->private(User::factory()->create())->create(['started_by_run_id' => $run->id]);
    ThreadShare::factory()->create(['thread_id' => $shared->id, 'user_id' => $viewer->id]);
    startedPullRequest($run, 3, now()->subDays(3)->toDateTimeString(), $shared);
    startedPullRequest($run, 4, now()->subDays(2)->toDateTimeString(), Thread::factory()->private($viewer)->create(['started_by_run_id' => $run->id]));

    $queries = function () use ($run, $viewer): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $numbers = array_column(BoardValueData::value($run->automation, $viewer)['markers'], 'number');
        DB::disableQueryLog();
        expect($numbers)->toBe([1, 3, 4]);

        return count(DB::getQueryLog());
    };
    $queries();
    $before = $queries();

    foreach (range(5, 12) as $number) {
        startedPullRequest($run, $number, now()->subDays(1)->toDateTimeString(), Thread::factory()->private(User::factory()->create())->create(['started_by_run_id' => $run->id]));
    }

    expect($queries())->toBe($before);
});

it('reads the cost of many runs in a constant number of queries', function (): void {
    $owner = User::factory()->create();
    $automation = Automation::factory()->create(['created_by_user_id' => $owner->id]);
    $count = function (int $runs) use ($automation, $owner): array {
        foreach (AutomationRun::factory()->count($runs)->create(['automation_id' => $automation->id]) as $run) {
            TaskRun::factory()->create(['automation_run_id' => $run->id, 'cost_usd' => 0, 'recorded_cost_usd' => 1]);
        }
        DB::flushQueryLog();
        DB::enableQueryLog();
        $cost = BoardValueData::cost($automation, $owner);
        DB::disableQueryLog();

        return [count(DB::getQueryLog()), $cost];
    };
    [$few] = $count(2);
    [$many, $cost] = $count(10);

    expect($many)->toBe($few)
        ->and($cost['byRun'])->toHaveCount(12)
        ->and(array_values(array_unique($cost['byRun'])))->toBe([1.0]);
});
