<?php

use App\Enums\RepositoryPermission;
use App\Models\LinearOauthConnection;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadComment;
use App\Models\User;
use Illuminate\Support\Facades\Queue;

it('hides comments, mentions and Linear tickets of a thread from a person who cannot open its repository', function (): void {
    askGitHubWhoOpensRepositories();
    Queue::fake();
    [$priya, $jonas] = [User::factory()->create(['name' => 'Priya Nair']), User::factory()->create(['name' => 'Jonas Lund'])];
    letOpen(Repository::factory()->create(['slug' => 'acme/widgets']), RepositoryPermission::Write, $priya);
    $thread = Thread::factory()->create(['repo' => 'acme/widgets']);
    LinearOauthConnection::factory()->create();

    $this->actingAs($jonas);
    $this->postJson(route('threads.comments.store', $thread), ['body' => 'Hi'])->assertNotFound();
    $this->getJson(route('threads.linear-issues.search', [$thread, 'q' => 'login']))->assertNotFound();
    $this->post(route('threads.linear-issues.store', $thread), ['issue' => 'ENG-7'])->assertNotFound();
    $this->getJson(route('threads.linear-issues.preview', [$thread, 'ENG-7']))->assertNotFound();
    Queue::assertNothingPushed();
    expect(ThreadComment::query()->count())->toBe(0);

    $this->actingAs($priya)->postJson(route('threads.comments.store', $thread), ['body' => '@Jonas Lund and @Jonas'])->assertOk();

    expect(ThreadComment::query()->sole()->mentions)->toBe([]);
});
