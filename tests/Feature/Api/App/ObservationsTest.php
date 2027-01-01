<?php

use App\Models\Observation;
use App\Models\User;
use App\Models\YakTask;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Tests\Support\ContractFixture;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-15 12:00:00'));
    config(['app.url' => 'https://yak.example.com']);
    URL::forceRootUrl('https://yak.example.com');
    URL::forceScheme('https');
    $this->user = User::factory()->create(['name' => 'Test person']);
    $this->headers = phoneHeadersFor($this->user);
});

it('answers an empty list, then lists observations with public task ids', function () {
    $empty = $this->getJson('/api/app/v1/observations', $this->headers)->assertOk()
        ->assertExactJson(['observations' => [], 'nextPage' => null, 'options' => ['repos' => []]]);
    ContractFixture::assertMatches('app', 'observations-empty', $empty->json());

    $task = YakTask::factory()->create(['public_id' => 'k7m2q9rt', 'started_by_user_id' => $this->user->id, 'thread_id' => null]);
    Observation::factory()->create([
        'repo' => 'example/api', 'summary' => 'A test in the upload suite fails one run in ten.', 'subject' => 'UploadRetryTest',
        'yak_task_id' => $task->id, 'created_at' => now()->subHour(),
    ]);
    Observation::factory()->declined()->create([
        'repo' => 'example/api', 'summary' => 'The failing test already has an open pull request.', 'subject' => 'UploadRetryTest',
        'reference_url' => 'https://github.com/example/api/pull/41', 'created_at' => now()->subMinutes(5),
    ]);

    $response = $this->getJson('/api/app/v1/observations', $this->headers)->assertOk()
        ->assertJsonCount(2, 'observations')
        ->assertJsonPath('observations.0.taskId', null)
        ->assertJsonPath('observations.0.outcome', 'declined')
        ->assertJsonPath('observations.1.taskId', 'k7m2q9rt')
        ->assertJsonPath('observations.1.taskUrl', 'https://yak.example.com/tasks/k7m2q9rt')
        ->assertJsonPath('nextPage', null)
        ->assertJsonPath('options.repos', ['example/api']);
    ContractFixture::assertMatches('app', 'observations', $response->json(), ['observations.*.id']);
});

it('hides the task of a private thread from everyone else', function () {
    $owner = User::factory()->create();
    $thread = privateThreadOf($owner);
    $task = YakTask::factory()->create(['thread_id' => $thread->id, 'started_by_user_id' => $owner->id]);
    Observation::factory()->create(['summary' => 'Hidden link', 'yak_task_id' => $task->id]);

    $this->getJson('/api/app/v1/observations', $this->headers)->assertOk()
        ->assertJsonCount(1, 'observations')
        ->assertJsonPath('observations.0.summary', 'Hidden link')
        ->assertJsonPath('observations.0.taskId', null)
        ->assertJsonPath('observations.0.taskUrl', null);

    $this->getJson('/api/app/v1/observations', phoneHeadersFor($owner))->assertOk()
        ->assertJsonPath('observations.0.taskId', $task->public_id);
});

it('filters by repository, outcome and search, and validates the query', function () {
    Observation::factory()->create(['repo' => 'example/api', 'summary' => 'Upload test is flaky', 'subject' => 'UploadTest']);
    Observation::factory()->declined()->create(['repo' => 'example/web', 'summary' => 'Checkout is slow', 'subject' => 'CartTest']);

    foreach ([
        'repo=example/web' => 'example/web', 'outcome=acted' => 'example/api', 'search=UPLOAD%20TEST' => 'example/api', 'search=carttest' => 'example/web',
    ] as $query => $repo) {
        $this->getJson("/api/app/v1/observations?{$query}", $this->headers)->assertOk()
            ->assertJsonCount(1, 'observations')->assertJsonPath('observations.0.repo', $repo);
    }
    $this->getJson('/api/app/v1/observations?search=' . urlencode('%_'), $this->headers)->assertOk()->assertJsonCount(0, 'observations');

    foreach (['outcome=maybe', 'page=0', 'repo=' . str_repeat('a', 256), 'search=' . str_repeat('a', 101)] as $query) {
        $this->getJson("/api/app/v1/observations?{$query}", $this->headers)->assertUnprocessable()
            ->assertJsonPath('error', 'validation_failed')
            ->assertJsonStructure(['details' => ['errors' => [strstr($query, '=', true)]]]);
    }
});

it('pages by 50 with one task query per page', function () {
    $tasks = YakTask::factory()->count(3)->create(['thread_id' => null]);
    Observation::factory()->count(51)->sequence(fn ($sequence) => [
        'created_at' => now()->subMinutes($sequence->index),
        'yak_task_id' => $tasks[$sequence->index % 3]->id,
    ])->create();
    DB::enableQueryLog();

    $this->getJson('/api/app/v1/observations', $this->headers)->assertOk()
        ->assertJsonCount(50, 'observations')->assertJsonPath('nextPage', 2);

    expect(collect(DB::getQueryLog())->filter(fn (array $query) => preg_match('/from [`"]tasks[`"]/', $query['query']) === 1))->toHaveCount(1);
    $this->getJson('/api/app/v1/observations?page=2', $this->headers)->assertOk()
        ->assertJsonCount(1, 'observations')->assertJsonPath('nextPage', null);
});
