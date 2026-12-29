<?php

use App\Http\Resources\AutomationBoard\BoardValueData;
use App\Models\AutomationRun;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\ThreadShare;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    $this->setUpScenario = function (): void {};
    ($this->setUpScenario)();

    // Each scenario of a test starts from the same empty state, without the cost of another app start.
    $this->nextScenario = function (): void {
        DB::rollBack();
        DB::beginTransaction();
        Cache::flush();
        auth()->forgetGuards();
        session()->flush();
        freezeTestClock();
        ($this->setUpScenario)();
    };
});

function boardAreaPullRequest(AutomationRun $run, int $number, string $closedAt, ?Thread $thread = null): void
{
    $thread ??= Thread::factory()->create(['started_by_run_id' => $run->id]);
    ThreadRepository::factory()->withPullRequest($number, 'merged')->create(['thread_id' => $thread->id, 'repo' => "acme/repo-{$number}", 'created_at' => $closedAt, 'pull_request_closed_at' => $closedAt]);
}

/** @return array{int, mixed} the number of queries and the result */
function boardAreaQueries(Closure $read): array
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    $result = $read();
    DB::disableQueryLog();

    return [count(DB::getQueryLog()), $result];
}

it('draws the newest pull requests the viewer may see and reads value and cost in constant queries', function (): void {
    (function (): void {
        $run = AutomationRun::factory()->create();
        $thread = Thread::factory()->create(['started_by_run_id' => $run->id]);

        ThreadRepository::query()->insert(array_map(function (int $number) use ($thread): array {
            $at = now()->subDays(100)->addDays($number);

            return ['thread_id' => $thread->id, 'repo' => "acme/repo-{$number}", 'role' => 'primary', 'sandbox_path' => '/workspace', 'pull_request_number' => $number, 'pull_request_state' => 'merged', 'pull_request_closed_at' => $at, 'created_at' => $at, 'updated_at' => $at];
        }, range(1, 61)));

        expect(array_column(BoardValueData::value($run->automation, User::factory()->create())['markers'], 'number'))->toBe(range(2, 61));
    })->call($this);

    ($this->nextScenario)();
    (function (): void {
        $viewer = User::factory()->create();
        $stranger = User::factory()->create();
        $run = AutomationRun::factory()->create();
        $private = fn (User $owner): Thread => Thread::factory()->private($owner)->create(['started_by_run_id' => $run->id]);
        boardAreaPullRequest($run, 1, now()->subDays(5)->toDateTimeString());
        boardAreaPullRequest($run, 2, now()->subDays(4)->toDateTimeString(), $private($stranger));
        $shared = $private($stranger);
        ThreadShare::factory()->create(['thread_id' => $shared->id, 'user_id' => $viewer->id]);
        boardAreaPullRequest($run, 3, now()->subDays(3)->toDateTimeString(), $shared);
        boardAreaPullRequest($run, 4, now()->subDays(2)->toDateTimeString(), $private($viewer));
        $read = fn (): array => array_column(BoardValueData::value($run->automation, $viewer)['markers'], 'number');

        $read();
        [$before, $numbers] = boardAreaQueries($read);
        foreach (range(5, 8) as $number) {
            boardAreaPullRequest($run, $number, now()->subDay()->toDateTimeString(), $private($stranger));
        }
        [$after] = boardAreaQueries($read);

        expect($numbers)->toBe([1, 3, 4])->and($after)->toBe($before);
    })->call($this);

    ($this->nextScenario)();
    (function (): void {
        $owner = User::factory()->create();
        $automation = AutomationRun::factory()->create()->automation;
        $automation->update(['created_by_user_id' => $owner->id]);
        $addRuns = function (int $count) use ($automation): void {
            foreach (AutomationRun::factory()->count($count)->create(['automation_id' => $automation->id]) as $run) {
                TaskRun::factory()->create(['automation_run_id' => $run->id, 'cost_usd' => 0, 'recorded_cost_usd' => 1]);
            }
        };
        $read = fn (): ?array => BoardValueData::cost($automation, $owner);

        $addRuns(2);
        [$few] = boardAreaQueries($read);
        $addRuns(8);
        [$many, $cost] = boardAreaQueries($read);

        expect($many)->toBe($few)
            ->and($cost['byRun'])->toHaveCount(11)
            ->and(array_values(array_filter($cost['byRun'])))->toBe(array_fill(0, 10, 1.0));
    })->call($this);
});
