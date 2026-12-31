<?php

use App\Http\Resources\ThreadRunLogData;
use App\Models\TaskLog;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadEvent;
use App\Models\ThreadShare;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\ThreadEventProjector;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Inertia\Testing\AssertableInertia as Assert;

function wiringRun(Thread $thread, int $sequence, array $attributes = []): TaskRun
{
    $task = YakTask::factory()->running()->create(['thread_id' => $thread->id]);
    $run = TaskRun::factory()->create(['thread_id' => $thread->id, 'yak_task_id' => $task->id, ...$attributes]);
    ThreadEvent::factory()->create(['thread_id' => $thread->id, 'sequence' => $sequence, 'type' => 'turn', 'payload' => ['turnId' => $run->id, 'state' => 'running']]);

    return $run;
}

function wiringEntry(Thread $thread, int $sequence, array $payload, int $secondsAgo = 0): void
{
    ThreadEvent::factory()->create(['thread_id' => $thread->id, 'sequence' => $sequence, 'type' => 'entry', 'payload' => $payload, 'created_at' => now()->subSeconds($secondsAgo)]);
}

function wiringText(string $text): array
{
    return ['role' => 'assistant', 'blocks' => [['type' => 'text', 'text' => $text]]];
}

function wiringTool(string $id, string $name, array $input): array
{
    return ['role' => 'assistant', 'blocks' => [['type' => 'tool_use', 'id' => $id, 'name' => $name, 'input' => $input]]];
}

function wiringOutput(string $id, string $text): array
{
    return ['role' => 'tool_result', 'toolUseId' => $id, 'isError' => false, 'text' => $text];
}

function wiringRunUrl(Thread $thread, TaskRun $run, string $query = ''): string
{
    return "/threads/{$thread->public_id}/runs/{$run->id}/log{$query}";
}

/** A run of many tool steps whose outputs all say "needle", written in one insert. */
function wiringLongRun(int $steps): array
{
    $thread = Thread::factory()->create();
    $run = wiringRun($thread, 1);
    $rows = [];

    foreach (range(0, $steps - 1) as $index) {
        foreach ([wiringTool("toolu_{$index}", 'Bash', ['command' => "echo {$index}"]), wiringOutput("toolu_{$index}", "needle {$index}")] as $offset => $payload) {
            $rows[] = ['thread_id' => $thread->id, 'sequence' => 2 + $index * 2 + $offset, 'type' => 'entry', 'payload' => json_encode($payload), 'created_at' => now()];
        }
    }

    ThreadEvent::query()->insert($rows);

    return [$thread, $run];
}

it('lists the steps of one run in order, pairs tool calls with their output and searches them literally', function (): void {
    $thread = Thread::factory()->create();
    $first = wiringRun($thread, 1);
    wiringEntry($thread, 2, ['role' => 'user', 'text' => 'Fix the bug in the config', 'kind' => 'prompt']);
    wiringEntry($thread, 3, wiringTool('toolu_1', 'Bash', ['command' => 'ls -la']), secondsAgo: 41);
    wiringEntry($thread, 4, wiringOutput('toolu_1', 'total 8 needle'));
    wiringEntry($thread, 5, wiringText('Done **now**, 100 tasks done'));
    wiringEntry($thread, 6, wiringTool('toolu_2', 'Read', ['file_path' => '/app/config/100%_done.php']));
    $second = wiringRun($thread, 7);
    wiringEntry($thread, 8, wiringText('needle in the second run'));
    wiringEntry($thread, 9, wiringText('still the second run'));
    $other = Thread::factory()->create();
    wiringRun($other, 1);
    wiringEntry($other, 2, wiringText('needle elsewhere'));
    $this->actingAs(User::factory()->create());

    $response = $this->getJson(wiringRunUrl($thread, $first))->assertOk();
    $entries = $response->json('entries');

    expect($response->json('nextCursor'))->toBeNull()
        ->and(array_column($entries, 'id'))->toBe([2, 3, 5, 6])
        ->and(array_column($entries, 'number'))->toBe([1, 2, 3, 4])
        ->and($entries[0]['kind'])->toBe('prompt')
        ->and($entries[1]['kind'])->toBe('tool')
        ->and($entries[1]['input'])->toBe('ls -la')
        ->and($entries[1]['subject'])->toBe('ls -la')
        ->and($entries[1]['output'])->toBe('total 8 needle')
        ->and($entries[1]['durationSeconds'])->toBe(41)
        ->and($entries[1]['isShellCommand'])->toBeTrue()
        ->and($entries[3]['isShellCommand'])->toBeFalse()
        ->and($entries[2]['html'])->toContain('<strong>now</strong>')
        ->and(array_column($this->getJson(wiringRunUrl($thread, $second))->json('entries'), 'id'))->toBe([8, 9]);

    foreach (['config' => [2, 6], 'needle' => [3], '100%_done' => [6], '/app/config' => [6], 'no such text' => []] as $search => $ids) {
        expect(array_column($this->getJson(wiringRunUrl($thread, $first, '?search=' . urlencode($search)))->json('entries'), 'id'))->toBe($ids, $search);
    }

    expect($this->getJson(wiringRunUrl($thread, $first, '?search=100+tasks'))->json('entries.0.number'))->toBe(3);
});

it('names compactions, retries and errors, and cuts long fields at 16 KB', function (): void {
    $thread = Thread::factory()->create();
    $run = wiringRun($thread, 1);
    wiringEntry($thread, 2, ['role' => 'system', 'subtype' => 'compacting']);
    wiringEntry($thread, 3, ['role' => 'system', 'subtype' => 'compact_boundary', 'trigger' => 'manual', 'preTokens' => 158400, 'postTokens' => 21543, 'durationMs' => 21900]);
    wiringEntry($thread, 4, ['role' => 'system', 'subtype' => 'compact_boundary', 'trigger' => 'auto', 'preTokens' => null, 'postTokens' => null, 'durationMs' => null]);
    wiringEntry($thread, 5, ['role' => 'system', 'subtype' => 'api_retry', 'cause' => 'overloaded', 'attempt' => 4, 'maxRetries' => 10]);

    foreach ([6 => [400, 'API Error: 400 Bad request'], 7 => [529, 'API Error: 529 Overloaded']] as $sequence => [$status, $text]) {
        $line = ['type' => 'result', 'subtype' => 'success', 'is_error' => true, 'api_error_status' => $status, 'result' => $text];
        wiringEntry($thread, $sequence, app(ThreadEventProjector::class)->project($line)[0]['data']);
    }

    wiringEntry($thread, 8, wiringTool('toolu_1', 'Bash', ['command' => 'cat big']));
    wiringEntry($thread, 9, wiringOutput('toolu_1', str_repeat('x', 40000)));

    $entries = $this->actingAs(User::factory()->create())->getJson(wiringRunUrl($thread, $run))->assertOk()->json('entries');

    expect(array_slice(array_column($entries, 'text'), 0, 6))->toBe([
        'Compacting conversation',
        'Compacted with /compact · 158,400 → 21,543 tokens',
        'Compacted automatically',
        "Claude's API is overloaded. Trying again (4 of 10)",
        'The run ended with an error',
        "Claude's API was overloaded and did not answer",
    ])
        ->and(strlen($entries[6]['output']))->toBe(16384)
        ->and($entries[6]['isTruncated'])->toBeTrue();
});

it('gives the page the runs that have events and opens the log it names', function (): void {
    $this->withoutVite();
    $thread = Thread::factory()->create();
    $first = wiringRun($thread, 1, ['started_at' => now()->subHour()]);
    wiringEntry($thread, 2, wiringText('One'));
    $second = wiringRun($thread, 3);
    wiringEntry($thread, 4, wiringText('Two'));
    TaskRun::factory()->create(['thread_id' => $thread->id, 'yak_task_id' => $first->yak_task_id]);
    $foreign = wiringRun(Thread::factory()->create(), 1);
    $this->actingAs(User::factory()->create());

    $this->get("/threads/{$thread->public_id}?log=2")->assertInertia(fn (Assert $page) => $page
        ->where('openLog', ['runId' => (string) $first->id, 'entryId' => 2])
        ->where('runs.0.runId', (string) $first->id)->where('runs.0.afterSequence', 2)->where('runs.0.model', $first->model)
        ->where('runs.0.startedAt', $first->started_at->toIso8601String())
        ->where('runs.1.runId', (string) $second->id)->where('runs.1.afterSequence', 4)
        ->missing('runs.2'));

    $expected = [
        'log=99' => null,
        'log=1' => null,
        'log=abc' => null,
        "run={$first->id}" => ['runId' => (string) $first->id, 'entryId' => null],
        "run={$foreign->id}" => null,
    ];

    foreach ($expected as $query => $openLog) {
        $this->get("/threads/{$thread->public_id}?{$query}")->assertInertia(fn (Assert $page) => $page->where('openLog', $openLog));
    }
});

it('marks a run active only while its turn has not ended', function (): void {
    $thread = Thread::factory()->create();
    $states = ['running' => true, 'pending' => true, 'waiting_for_account' => true, 'completed' => false, 'stopped_by_guard' => false, 'failed' => false, 'interrupted' => false];
    $expected = [];

    foreach ($states as $state => $isActive) {
        $run = wiringRun($thread, count($expected) * 2 + 1);
        $run->forceFill(['turn_state' => $state])->save();
        wiringEntry($thread, count($expected) * 2 + 2, wiringText($state));
        $expected[(string) $run->id] = $isActive;
    }

    expect(collect(ThreadRunLogData::runs($thread))->pluck('isActive', 'runId')->all())->toBe($expected);
});

it('shows a person a private thread is shared with the active run as active', function (): void {
    $this->withoutVite();
    $thread = Thread::factory()->private()->create();
    wiringRun($thread, 1)->forceFill(['turn_state' => 'running'])->save();
    wiringEntry($thread, 2, wiringText('live'));
    $reader = User::factory()->create();
    ThreadShare::factory()->create(['thread_id' => $thread->id, 'user_id' => $reader->id]);

    $this->actingAs($reader)->get("/threads/{$thread->public_id}")->assertInertia(fn (Assert $page) => $page
        ->where('canDrive', true)->where('runs.0.isActive', true));
});

it('answers an empty list for a run without events and 404 for a run the viewer may not read', function (): void {
    $thread = Thread::factory()->create();
    $empty = TaskRun::factory()->create(['thread_id' => $thread->id, 'yak_task_id' => YakTask::factory()->create(['thread_id' => $thread->id])->id]);
    $foreign = wiringRun(Thread::factory()->create(), 1);
    $hidden = Thread::factory()->private()->create();
    $hiddenRun = wiringRun($hidden, 1);
    wiringEntry($hidden, 2, wiringText('needle'));
    $task = YakTask::factory()->success()->create();
    $hiddenLegacy = Thread::factory()->private()->create(['is_legacy' => true, 'legacy_root_task_id' => $task->id]);
    $this->actingAs(User::factory()->create());

    $this->getJson(wiringRunUrl($thread, $empty))->assertOk()->assertExactJson(['entries' => [], 'nextCursor' => null]);
    $this->getJson(wiringRunUrl($thread, $foreign))->assertNotFound();
    $this->getJson(wiringRunUrl($hidden, $hiddenRun))->assertNotFound();
    $this->getJson(wiringRunUrl($hidden, $hiddenRun, '?search=needle&cursor=0'))->assertNotFound();
    $this->getJson("/threads/{$hiddenLegacy->public_id}/tasks/{$task->public_id}/log")->assertNotFound();
});

it('reads the log of a task of a legacy thread, also after the task moved, and refuses another task', function (): void {
    $task = YakTask::factory()->success()->create();
    $thread = Thread::factory()->create(['is_legacy' => true, 'legacy_root_task_id' => $task->id]);
    $task->forceFill(['thread_id' => Thread::factory()->create()->id])->save();
    TaskLog::create(['yak_task_id' => $task->id, 'level' => 'info', 'message' => 'Starting Claude agent', 'created_at' => now()]);
    $log = TaskLog::create(['yak_task_id' => $task->id, 'level' => 'info', 'message' => 'Pushed branch', 'created_at' => now()]);
    $other = YakTask::factory()->success()->create();
    $this->actingAs(User::factory()->create());
    $url = "/threads/{$thread->public_id}/tasks/{$task->public_id}/log";

    expect(array_column($this->getJson($url)->assertOk()->json('entries'), 'text'))->toBe(['Starting Claude agent', 'Pushed branch'])
        ->and(array_column($this->getJson("{$url}?search=Pushed")->assertOk()->json('entries'), 'text'))->toBe(['Pushed branch'])
        ->and(ThreadRunLogData::locate($thread, $log->id))->toBe(['runId' => $task->public_id, 'entryId' => $log->id])
        ->and(ThreadRunLogData::locate($thread, $log->id + 999))->toBeNull();

    $this->getJson("/threads/{$thread->public_id}/tasks/{$other->public_id}/log")->assertNotFound();
});

it('pages a long run by 50 with work that does not grow with the length of the run', function (): void {
    [$thread, $run] = wiringLongRun(260);
    [$shortThread, $shortRun] = wiringLongRun(120);
    $this->actingAs(User::factory()->create());

    $read = 0;
    Event::listen('eloquent.retrieved: ' . ThreadEvent::class, function () use (&$read): void {
        $read++;
    });
    $cost = function (string $url) use (&$read): array {
        $read = 0;
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->getJson($url)->assertOk()->assertJsonCount(50, 'entries');
        DB::disableQueryLog();

        return [count(DB::getQueryLog()), $read];
    };
    // The first request also loads what later ones keep.
    $this->getJson(wiringRunUrl($shortThread, $shortRun))->assertOk();

    foreach (['', '?search=needle'] as $query) {
        $long = $cost(wiringRunUrl($thread, $run, $query));

        expect($long)->toBe($cost(wiringRunUrl($shortThread, $shortRun, $query)), "query: {$query}")
            ->and($long[1])->toBeLessThan(400);
    }

    $first = $this->getJson(wiringRunUrl($thread, $run))->json();
    $next = $this->getJson(wiringRunUrl($thread, $run, "?cursor={$first['nextCursor']}"))->json();

    expect($first['nextCursor'])->toBe($first['entries'][49]['id'])
        ->and($next['entries'][0]['id'])->toBe($first['nextCursor'] + 2);

    $seen = [];
    $cursor = 0;
    $pages = 0;

    do {
        $page = $this->getJson(wiringRunUrl($thread, $run, "?search=needle&cursor={$cursor}"))->assertOk()->json();
        $seen = [...$seen, ...array_column($page['entries'], 'id')];
        $cursor = $page['nextCursor'];
        $pages++;
    } while ($cursor !== null && $pages < 10);

    expect($seen)->toHaveCount(260)->and(array_unique($seen))->toHaveCount(260)->and($pages)->toBe(6)
        ->and(count($page['entries']))->toBe(10)
        ->and($page['entries'][9]['number'])->toBe(260);
});

it('limits searches of a run log per viewer and lets a plain page through', function (): void {
    $thread = Thread::factory()->create();
    $run = wiringRun($thread, 1);
    $user = User::factory()->create();

    foreach (range(1, 119) as $unused) {
        RateLimiter::hit("run-log-search:{$user->id}", 60);
    }

    $this->actingAs($user)->getJson(wiringRunUrl($thread, $run, '?search=needle'))->assertOk();
    $this->actingAs($user)->getJson(wiringRunUrl($thread, $run, '?search=needle'))->assertStatus(429);
    $this->actingAs($user)->getJson(wiringRunUrl($thread, $run))->assertOk();
    $this->actingAs(User::factory()->create())->getJson(wiringRunUrl($thread, $run, '?search=needle'))->assertOk();
});
