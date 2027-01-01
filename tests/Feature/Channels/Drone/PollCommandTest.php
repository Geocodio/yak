<?php

use App\Jobs\ProcessCIResultJob;
use App\Models\Repository;
use App\Models\YakTask;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;

beforeEach(function (): void {
    Queue::fake();
    config()->set('yak.channels.drone', ['url' => 'https://drone.example.com', 'token' => 'test-token']);
});

it('queues a result for each waiting Drone task whose build is finished, and goes on after an error', function (): void {
    Log::spy()->shouldReceive('channel')->andReturnSelf();
    Repository::factory()->create(['slug' => 'acme/app', 'ci_system' => 'drone']);
    Repository::factory()->create(['slug' => 'acme/gh', 'ci_system' => 'github_actions']);
    Repository::factory()->create(['slug' => 'acme/off', 'ci_system' => 'drone', 'is_active' => false]);
    $task = fn (?string $branch, string $repo = 'acme/app'): YakTask => YakTask::factory()->awaitingCi()->create(['repo' => $repo, 'branch_name' => $branch]);

    $broken = $task('broken');
    $passed = $task('passed');
    $failed = $task('failed');
    $task('running');
    $task('no-commit');
    $task(null);
    $task('other-ci', 'acme/gh');
    $task('inactive', 'acme/off');
    YakTask::factory()->create(['repo' => 'acme/app', 'branch_name' => 'done']);

    $api = 'drone.example.com/api/repos/acme/app/builds';
    $build = fn (int $number, string $status, ?string $sha = 'abc123') => Http::response([['number' => $number, 'status' => $status, 'started' => now()->timestamp, 'link' => 'https://drone.example.com/b', 'after' => $sha]]);
    // Strict fakes: a request for any other branch or repository fails the test.
    Http::fake([
        "{$api}?branch=broken" => fn () => throw new RuntimeException('Drone down'),
        "{$api}?branch=passed" => $build(100, 'success'),
        "{$api}?branch=failed" => $build(101, 'failure'),
        "{$api}?branch=running" => $build(102, 'running'),
        "{$api}?branch=no-commit" => $build(103, 'success', null),
        "{$api}/101" => Http::response(['stages' => [['number' => 1, 'steps' => [['number' => 19, 'status' => 'failure']]]]]),
        "{$api}/101/logs/1/19" => Http::response([['out' => 'it broke']]),
    ]);

    $this->artisan('yak:poll-drone-ci')->assertSuccessful();

    expect(Queue::pushed(ProcessCIResultJob::class)->map(fn (ProcessCIResultJob $job): array => [$job->task->id, $job->passed, $job->output, $job->commitSha])->all())
        ->toBe([[$passed->id, true, null, 'abc123'], [$failed->id, false, "it broke\n", 'abc123']]);
    Log::shouldHaveReceived('warning')->once()->with('Drone poll failed', ['task_id' => $broken->id, 'error' => 'Drone down']);
});

it('polls a repository whose .yak/config.yml says drone', function (): void {
    $repository = Repository::factory()->create(['slug' => 'acme/app', 'ci_system' => 'github_actions']);
    $task = YakTask::factory()->awaitingCi()->create(['repo' => $repository->slug, 'branch_name' => 'yak/task-1']);
    fakeYakFiles(['config.yml' => "version: 1\nci: drone\n"]);
    Http::fake(['drone.example.com/api/repos/acme/app/builds*' => Http::response([['number' => 100, 'status' => 'success', 'started' => now()->timestamp, 'link' => 'https://drone.example.com/b', 'after' => 'abc123']])]);

    $this->artisan('yak:poll-drone-ci')->assertSuccessful();

    Queue::assertPushed(ProcessCIResultJob::class, fn (ProcessCIResultJob $job): bool => $job->task->id === $task->id);
});

it('runs every minute without overlapping', function (): void {
    $event = collect(app(Schedule::class)->events())->sole(fn ($event): bool => str_contains((string) $event->command, 'yak:poll-drone-ci'));

    expect($event->expression)->toBe('* * * * *')->and($event->withoutOverlapping)->toBeTrue();
});
