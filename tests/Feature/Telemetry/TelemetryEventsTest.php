<?php

use App\Enums\TaskStatus;
use App\Facades\Telemetry;
use App\Models\PrReview;
use App\Models\TaskRun;
use App\Models\TelemetryEvent;
use App\Models\YakTask;
use App\Services\Telemetry\Contracts\TelemetrySink;
use App\Services\Telemetry\RunContext;
use App\Services\Telemetry\Sinks\DatabaseSink;
use App\Services\Telemetry\Sinks\NullSink;
use App\Services\Telemetry\Telemetry as TelemetryService;
use App\Support\TaskContext;
use Illuminate\Console\Scheduling\Schedule;

afterEach(function () {
    TaskContext::clear();
    RunContext::clear();
});

it('writes an event with the repository and source of its task', function () {
    $task = YakTask::factory()->create(['repo' => 'acme/widgets', 'source' => 'linear']);

    Telemetry::record('feature.used', ['feature' => 'follow_up'], task: $task, durationMs: 42, value: 3.5);

    $event = TelemetryEvent::sole();
    expect([$event->name, $event->repo, $event->source, $event->yak_task_id, $event->duration_ms, $event->value])
        ->toBe(['feature.used', 'acme/widgets', 'linear', $task->id, 42, 3.5])
        ->and($event->properties)->toBe(['feature' => 'follow_up'])
        ->and($event->occurred_at->equalTo(now()))->toBeTrue();
});

it('takes the task and the run from the context, and notes the subject', function () {
    $task = YakTask::factory()->create();
    $review = PrReview::factory()->create(['yak_task_id' => $task->id]);
    $run = TaskRun::factory()->create(['yak_task_id' => $task->id]);
    TaskContext::set($task);
    RunContext::set($run->id);

    Telemetry::record('review.submitted', subject: $review);

    $event = TelemetryEvent::sole();
    expect([$event->yak_task_id, $event->task_run_id, $event->subject_type, $event->subject_id, $event->properties])
        ->toBe([$task->id, $run->id, 'PrReview', $review->id, null]);
});

it('times a callback, and records a failure before it throws it on', function () {
    $value = Telemetry::time('sandbox.create', fn (): string => 'ready', ['container' => 'task-1']);

    expect(fn () => Telemetry::time('git.push', fn () => throw new RuntimeException('boom')))->toThrow(RuntimeException::class, 'boom');

    $created = TelemetryEvent::where('name', 'sandbox.create')->sole();
    $failed = TelemetryEvent::where('name', 'git.push')->sole();
    expect($value)->toBe('ready')
        ->and($created->properties)->toBe(['container' => 'task-1'])
        ->and($created->duration_ms)->toBeInt()->toBeLessThan(1000)
        ->and($failed->properties)->toBe(['failed' => true, 'exception' => 'RuntimeException'])
        ->and($failed->duration_ms)->toBeInt()->toBeLessThan(1000);
});

it('writes nothing while telemetry is off, and still runs the work', function () {
    foreach ([new DatabaseSink, new NullSink] as $sink) {
        $telemetry = new TelemetryService($sink, enabled: false);
        $telemetry->record('feature.used', ['feature' => 'steering']);

        expect($telemetry->time('git.push', fn (): string => 'pushed'))->toBe('pushed')
            ->and($telemetry->enabled())->toBeFalse();
    }

    expect(TelemetryEvent::count())->toBe(0);
});

it('never breaks the caller when the event cannot be written', function () {
    $sink = new class implements TelemetrySink
    {
        public int $writes = 0;

        public function write(array $row): void
        {
            $this->writes++;

            throw new RuntimeException('disk full');
        }
    };

    (new TelemetryService($sink, enabled: true))->record('feature.used');

    expect($sink->writes)->toBe(1);
});

it('records every status change of a task, and what it cost once it is finished', function () {
    $task = YakTask::factory()->create(['created_at' => now()->subMinutes(10), 'cost_usd' => 1.25, 'num_turns' => 12, 'duration_ms' => 90_000]);

    $task->update(['status' => TaskStatus::Running, 'started_at' => now()->subMinutes(9)]);

    expect(TelemetryEvent::where('name', 'task.status_changed')->sole()->properties)->toMatchArray(['from' => 'pending', 'to' => 'running'])
        ->and(TelemetryEvent::where('name', 'task.finished')->count())->toBe(0);

    $task->update(['status' => TaskStatus::Success, 'completed_at' => now()]);

    $finished = TelemetryEvent::where('name', 'task.finished')->sole();
    expect($finished->properties)->toMatchArray(['status' => 'success', 'has_pr' => false, 'is_follow_up' => false, 'cost_usd' => 1.25, 'num_turns' => 12, 'agent_ms' => 90_000, 'queue_wait_ms' => 60_000])
        ->and($finished->duration_ms)->toBe(600_000);
});

it('prunes events past the retention window and keeps the runs', function () {
    config(['yak.telemetry.retention_days' => 30]);
    TelemetryEvent::factory()->create(['occurred_at' => now()->subDays(31)]);
    TelemetryEvent::factory()->create(['occurred_at' => now()->subDays(29)]);
    TaskRun::factory()->create(['started_at' => now()->subDays(400)]);

    $this->artisan('yak:telemetry:prune')->expectsOutputToContain('Pruned 1 telemetry event(s) older than 30 days.')->assertSuccessful();

    expect(TelemetryEvent::count())->toBe(1)->and(TaskRun::count())->toBe(1);
});

it('exports the runs and events of the last month as csv or json lines', function () {
    TaskRun::factory()->create(['started_at' => now()->subDay(), 'cost_usd' => 1.5]);
    TaskRun::factory()->create(['started_at' => now()->subDays(2), 'cost_usd' => 2.5]);
    TaskRun::factory()->create(['started_at' => now()->subDays(40)]);
    TelemetryEvent::factory()->create(['occurred_at' => now()->subDay()]);
    $csv = (string) tempnam(sys_get_temp_dir(), 'runs');
    $jsonl = (string) tempnam(sys_get_temp_dir(), 'events');

    $this->artisan('yak:telemetry:export', ['table' => 'runs', '--output' => $csv])->expectsOutputToContain('Exported 2 runs row(s)')->assertSuccessful();
    $this->artisan('yak:telemetry:export', ['table' => 'events', '--format' => 'jsonl', '--output' => $jsonl])->assertSuccessful();
    $rows = array_map(fn (string $line): array => str_getcsv($line, escape: '\\'), file($csv, FILE_IGNORE_NEW_LINES));
    $event = json_decode((string) file_get_contents($jsonl), true);
    unlink($csv);
    unlink($jsonl);

    expect($rows)->toHaveCount(3)
        ->and(array_column([array_combine($rows[0], $rows[1]), array_combine($rows[0], $rows[2])], 'cost_usd'))->toEqual([2.5, 1.5])
        ->and($event['name'])->toBe('feature.used')
        ->and($event['properties'])->toBe('{"feature":"follow_up"}');
});

it('refuses to export an unknown table or format', function (array $arguments, string $message) {
    $this->artisan('yak:telemetry:export', $arguments)->expectsOutputToContain($message)->assertFailed();
})->with([
    'table' => [['table' => 'nope'], "Unknown table 'nope'"],
    'format' => [['table' => 'runs', '--format' => 'xml'], "Unknown format 'xml'"],
]);

it('schedules the flush every minute and the pruning every day', function () {
    $event = fn (string $command) => collect(app(Schedule::class)->events())->sole(fn ($event): bool => str_contains($event->command ?? '', $command));

    $flush = $event('telemetry:flush');
    expect([$flush->expression, $flush->withoutOverlapping, $flush->expiresAt])->toBe(['* * * * *', true, 5])
        ->and($event('yak:prune-thread-events')->expression)->toBe('0 0 * * *')
        ->and($event('yak:telemetry:prune')->expression)->toBe('0 0 * * *');
});
