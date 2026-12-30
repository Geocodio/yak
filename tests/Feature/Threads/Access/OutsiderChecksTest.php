<?php

use App\DataTransferObjects\ThreadMessageInput;
use App\Enums\ConnectionAccess;
use App\Enums\MessageDelivery;
use App\Enums\RepositoryPermission;
use App\Enums\ThreadShareMode;
use App\Exceptions\ThreadActionRefused;
use App\Mail\ThreadAccessGivenMail;
use App\Models\Artifact;
use App\Models\BranchDeployment;
use App\Models\Connection;
use App\Models\PrReview;
use App\Models\Repository;
use App\Models\SshKey;
use App\Models\StepHold;
use App\Models\Thread;
use App\Models\ThreadAccessRequest;
use App\Models\ThreadRepository;
use App\Models\ThreadShare;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Connections\ConnectionSensitivity;
use App\Services\CoOwner\GitHubWriteAccess;
use App\Services\PaletteSearch;
use App\Services\PreviewAccess;
use App\Services\Remote\RemoteRead;
use App\Services\Ssh\SshAccess;
use App\Services\Threads\Holds\HoldAnswerers;
use App\Services\Threads\PullRequests\OpenPullRequest;
use App\Services\Threads\ThreadList;
use App\Services\Threads\ThreadMessageSender;
use App\Services\Threads\ThreadSharing;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;

/*
 * The permission checks that only somebody else than a plain stranger can notice: a person the private thread is
 * shared with, or an answer built for a person who is not the one signed in.
 */

beforeEach(function (): void {
    $this->withoutVite();
    Queue::fake();
    Mail::fake();
    $this->owner = User::factory()->withGitHub(701, 'owner')->create(['name' => 'Olive Owner']);
    $this->guest = User::factory()->withGitHub(702, 'guest')->create(['name' => 'Gus Guest']);
    $this->stranger = User::factory()->withGitHub(703, 'stranger')->create(['name' => 'Sid Stranger']);
    $this->thread = Thread::factory()->private($this->owner)->create(['title' => 'Rocket budget', 'repo' => 'acme/widgets']);
    ThreadShare::factory()->create(['thread_id' => $this->thread->id, 'user_id' => $this->guest->id]);
});

it('tells a shared person that they neither own, share nor move the thread', function (): void {
    foreach (['owner' => true, 'guest' => false] as $person => $isOwner) {
        $this->actingAs($this->{$person})->get(route('threads.show', $this->thread))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('thread.isOwner', $isOwner)
                ->where('thread.canShare', $isOwner)
                ->where('thread.sharedWithCount', $isOwner ? 1 : 0)
                ->where('teleport.canTeleport', $isOwner));
    }
});

it('keeps moving a private thread to a computer and publishing it with its owner', function (): void {
    $this->actingAs($this->guest)->post(route('threads.teleport-request.store', $this->thread), ['acknowledged_private_publish' => true])
        ->assertStatus(409);

    expect($this->thread->fresh()->waiting_for_computer_at)->toBeNull()
        ->and(fn () => app(OpenPullRequest::class)->assertMayPublish($this->thread, $this->guest))
        ->toThrow(ThreadActionRefused::class, 'publish it to GitHub');

    app(OpenPullRequest::class)->assertMayPublish($this->thread, $this->owner);
});

it('lets only the owner open a shared file of a private thread to the team', function (): void {
    $task = YakTask::factory()->create(['thread_id' => $this->thread->id]);
    $file = Artifact::factory()->shared()->create(['yak_task_id' => $task->id]);
    $url = route('threads.shared-files.team-share', [$this->thread, $file->public_id]);

    $this->actingAs($this->guest)->putJson($url, ['shared' => true])->assertForbidden();
    expect($file->fresh()->shared_with_team)->toBeFalse();

    $this->actingAs($this->owner)->putJson($url, ['shared' => true])->assertOk()->assertJson(['sharedWithTeam' => true]);
});

it('offers for a mention and a review only the people who can see the thread', function (): void {
    ThreadRepository::factory()->for($this->thread)->changes()->withPullRequest(7)->create(['repo' => 'acme/widgets']);

    $people = $this->actingAs($this->owner)->getJson(route('threads.people.index', $this->thread))->assertOk()->json('people');
    $reviewers = $this->getJson(route('threads.pull-requests.show', $this->thread))->assertOk()->json('reviewerOptions');

    expect(array_column($people, 'name'))->toBe(['Gus Guest'])
        ->and(array_column($reviewers, 'login'))->toBe(['guest']);
});

it('leaves an access request open when the thread is shared with somebody else', function (): void {
    $request = ThreadAccessRequest::factory()->create(['thread_id' => $this->thread->id, 'user_id' => $this->stranger->id]);

    app(ThreadSharing::class)->apply($this->thread, $this->owner, ThreadShareMode::People, [$this->guest->id]);

    expect($request->fresh()->status->value)->toBe('pending');
    Mail::assertNotQueued(ThreadAccessGivenMail::class);
});

it('asks nothing about a sensitive connection that everyone who sees the thread may use', function (): void {
    $connection = Connection::factory()->sensitive()->create(['access' => ConnectionAccess::Chosen]);
    $connection->users()->attach([$this->owner->id, $this->guest->id]);

    expect(app(ConnectionSensitivity::class)->guard($this->thread, $connection, $this->owner))->toBeNull();
});

it('does not wait for, or take, the answer of a person who cannot see the thread', function (): void {
    $repository = Repository::factory()->create(['slug' => 'acme/widgets']);
    letOpen($repository, RepositoryPermission::Write, $this->owner, $this->guest, $this->stranger);
    askGitHubWhoOpensRepositories();
    RemoteRead::put(GitHubWriteAccess::readKey($repository, $this->owner), 'read');
    RemoteRead::put(GitHubWriteAccess::readKey($repository, $this->guest), 'read');

    // Nothing is known about the stranger's write access, and nothing needs to be: the rule is not pending.
    $rule = HoldAnswerers::forNewHold($this->thread);
    expect($rule['answerable_by'])->toBe(HoldAnswerers::DRIVERS)
        ->and($rule['answerer_ids'])->toEqualCanonicalizing([$this->owner->id, $this->guest->id]);

    foreach ([$this->guest, $this->stranger] as $writer) {
        RemoteRead::put(GitHubWriteAccess::readKey($repository, $writer), 'write');
    }
    StepHold::factory()->create(['thread_id' => $this->thread->id, 'answerable_by' => HoldAnswerers::WRITERS]);

    expect(HoldAnswerers::canAnswer($this->thread, $this->guest))->toBeTrue()
        ->and(HoldAnswerers::canAnswer($this->thread, $this->stranger))->toBeFalse();
});

it('finds no hidden thread and no review of its pull request in the search palette', function (): void {
    $row = ThreadRepository::factory()->for($this->thread)->changes()->withPullRequest(7)->create(['repo' => 'acme/widgets']);
    PrReview::factory()->create(['repo' => 'acme/widgets', 'pr_number' => 7, 'pr_url' => $row->pull_request_url]);
    $found = fn (User $person): array => [
        count(app(PaletteSearch::class)->search($person, 'Rocket')['threads']),
        array_column(app(PaletteSearch::class)->search($person, 'acme/widgets')['pullRequests'], 'number'),
    ];

    // Nobody is signed in, so only the search's own filter keeps the stranger out.
    expect($found($this->guest))->toBe([1, [7]])
        ->and($found($this->stranger))->toBe([0, []]);
});

it('builds no list row, review count or "has threads" from a thread the person cannot see', function (): void {
    ThreadRepository::factory()->for($this->thread)->changes()->withPullRequest(7)->create(['repo' => 'acme/widgets']);

    // The stranger started the thread and can no longer see it: it still counts as theirs, so only visibility drops it.
    $this->thread->forceFill(['created_by_user_id' => $this->stranger->id])->save();

    $seen = fn (User $person): array => [
        count(ThreadList::rowsFor($person, [$this->thread->id], $this->thread->status->value)),
        ThreadList::for($person)['reviewCount'],
        ThreadList::for($person)['hasAnyThreads'],
    ];

    expect($seen($this->owner))->toBe([1, 1, true])
        ->and($seen($this->stranger))->toBe([0, 0, false]);
});

it('refuses a message and a shell to a person who cannot see the thread', function (): void {
    $input = new ThreadMessageInput('Show me the numbers', null, null, null, MessageDelivery::Steer, null);

    expect(fn () => app(ThreadMessageSender::class)->send($this->thread, $this->stranger, $input))
        ->toThrow(ThreadActionRefused::class, 'You cannot send messages to this thread.')
        ->and(ThreadTurnMessage::query()->count())->toBe(0);

    foreach ([$this->owner, $this->stranger] as $person) {
        SshKey::factory()->forUser($person)->create();
    }

    expect(app(SshAccess::class)->drivers($this->thread)->pluck('id')->all())->toBe([$this->owner->id]);
});

it('keeps the preview of a repository away from a person who cannot open it', function (): void {
    $repository = Repository::factory()->create(['slug' => 'acme/closed']);
    letOpen($repository, RepositoryPermission::Read, $this->owner);
    askGitHubWhoOpensRepositories();
    $task = YakTask::factory()->create(['thread_id' => null, 'repo' => 'acme/closed']);
    $deployment = BranchDeployment::factory()->running()->create(['repository_id' => $repository->id, 'yak_task_id' => $task->id, 'hostname' => 'closed.test']);

    expect(app(PreviewAccess::class)->mayEnter($deployment->hostname, $this->owner->id))->toBeTrue()
        ->and(app(PreviewAccess::class)->mayEnter($deployment->hostname, $this->stranger->id))->toBeFalse();
});

it('opens the live channel of a repository only to who can open it', function (): void {
    $repository = Repository::factory()->create(['slug' => 'acme/closed']);
    letOpen($repository, RepositoryPermission::Read, $this->owner);
    askGitHubWhoOpensRepositories();
    config([
        'broadcasting.default' => 'reverb',
        'broadcasting.connections.reverb.key' => 'test-key',
        'broadcasting.connections.reverb.secret' => 'test-secret',
        'broadcasting.connections.reverb.app_id' => 'test-app',
    ]);
    Broadcast::purge();
    require base_path('routes/channels.php');
    $join = fn (User $person) => $this->actingAs($person)->post('/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => "private-repository.{$repository->id}"]);

    $join($this->owner)->assertOk();
    $join($this->stranger)->assertForbidden();
});
