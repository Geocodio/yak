<?php

use App\DataTransferObjects\RepositoryAccessResult;
use App\Enums\PublicTextCheckKind;
use App\Enums\ThreadKind;
use App\Enums\ThreadListFilter;
use App\Http\Resources\Redesign\ThreadBoardData;
use App\Http\Resources\Redesign\ThreadPublicReviewData;
use App\Jobs\DeliverPublicTextsJob;
use App\Models\ClaudeAccount;
use App\Models\PublicTextCheck;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Push\ThreadPresence;
use App\Services\Push\ThreadPushNotification;
use App\Services\Remote\RemoteAudience;
use App\Services\Stacks\ChildSpawner;
use App\Services\Stacks\PublicTextChecks;
use App\Services\Threads\Contracts\SessionFileSync;
use App\Services\Threads\Repos\RepositoryAccess;
use App\Services\Threads\ThreadList;
use App\Services\Threads\ThreadRequestStatus;
use App\Support\AppEmbedRoutes;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\FakePushEndpoint;
use Tests\Support\FakeSessionFileSync;

beforeEach(function () {
    Queue::fake()->except(DeliverPublicTextsJob::class);
    app()->instance(SessionFileSync::class, new FakeSessionFileSync);
    app()->instance(RepositoryAccess::class, new class extends RepositoryAccess
    {
        public function __construct() {}

        public function lookup(string $slug, RemoteAudience $audience): array
        {
            return ['result' => $this->check($slug), 'state' => 'ready'];
        }

        public function check(string $slug, ?Thread $thread = null): RepositoryAccessResult
        {
            return new RepositoryAccessResult(true);
        }
    });
    Repository::factory()->create(['slug' => 'acme/app', 'is_active' => true]);
    Repository::factory()->public()->create(['slug' => 'acme/open', 'is_active' => true]);
    $this->owner = User::factory()->create(['name' => 'Jane Cooper']);
    $this->parent = Thread::factory()->create(['repo' => 'acme/app', 'title' => 'Rollout', 'branch' => 'yak/rollout', 'created_by_user_id' => $this->owner->id, 'owner_user_id' => $this->owner->id, 'claude_account_id' => ClaudeAccount::factory()->create()->id]);
    ThreadRepository::factory()->create(['thread_id' => $this->parent->id, 'repo' => 'acme/app', 'role' => 'primary']);
    YakTask::factory()->create(['thread_id' => $this->parent->id, 'started_by_user_id' => $this->owner->id]);
});

function reviewChild(Thread $parent, User $requester): Thread
{
    return app(ChildSpawner::class)->spawn($parent, 'helper', "Helper: move the flag.\nKeep it small.", ThreadKind::Implement, null, repo: 'acme/open', title: 'Helper', requester: $requester);
}

it('shows the waiting brief on the sub-thread page, with a Review step and the status Needs review', function () {
    $child = reviewChild($this->parent, $this->owner);

    $this->actingAs($this->owner)->get("/threads/{$child->public_id}")->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('publicReview.rootId', $this->parent->public_id)
        ->where('publicReview.canDrive', true)
        ->where('publicReview.decider', null)
        ->has('publicReview.waitingSince')
        ->where('publicReview.checks.0.kind', 'brief')
        ->where('publicReview.checks.0.repo', 'acme/open')
        ->where('request.status.key', 'needs_you')
        ->where('request.status.label', 'Needs review')
        ->where('progress.steps.0.state', 'done')
        ->where('progress.steps.1.key', 'review')
        ->where('progress.steps.1.state', 'current')
        ->where('progress.steps.2.key', 'picked_up')
        ->where('progress.steps.2.state', 'upcoming'));
});

it('leaves the review card off once the brief was sent, and the Review step for a thread that never had one', function () {
    $child = reviewChild($this->parent, $this->owner);
    app(PublicTextChecks::class)->send(PublicTextCheck::query()->where('to_thread_id', $child->id)->sole(), "Helper\n\nMove the flag.", $this->owner);

    // Until an agent picks the task up, Review is the step the sub-thread waits on, so the page still reads as queued.
    $this->actingAs($this->owner)->get("/threads/{$child->public_id}")->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('publicReview', null)
        ->where('request.status.label', 'Working')
        ->where('progress.steps.0.state', 'done')
        ->where('progress.steps.1.key', 'review')
        ->where('progress.steps.1.state', 'current')
        ->where('progress.steps.2.state', 'upcoming'));

    $this->actingAs($this->owner)->get("/threads/{$this->parent->public_id}")->assertOk()->assertInertia(fn (Assert $page) => $page->where('publicReview', null));

    $plain = app(ChildSpawner::class)->spawn($this->parent, 'plain', 'Do the thing.', ThreadKind::Implement, null, title: 'Plain', requester: $this->owner);

    $this->actingAs($this->owner)->get("/threads/{$plain->public_id}")->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('publicReview', null)
        ->where('progress.steps.1.key', 'picked_up'));
});

it('names the person who decides for somebody who cannot drive the main thread', function () {
    $child = reviewChild($this->parent, $this->owner);
    $stranger = User::factory()->create();
    $this->parent->forceFill(['visibility' => 'private'])->save();

    $review = ThreadPublicReviewData::for(Thread::query()->withoutGlobalScopes()->findOrFail($child->id), $stranger);

    expect($review['canDrive'])->toBeFalse()
        ->and($review['decider'])->toBe('Jane Cooper')
        ->and($review['checks'][0]['kind'])->toBe('brief')
        ->and(ThreadPublicReviewData::for($child, $this->owner)['decider'])->toBeNull();
});

it('names the same person on the board and on the sub-thread page when the brief belongs to someone else', function () {
    $requester = User::factory()->create(['name' => 'Sam Reyes']);
    $child = reviewChild($this->parent, $requester);
    Gate::before(fn (User $user, string $ability) => $ability === 'drive' ? false : null);

    $row = collect(ThreadBoardData::for($this->parent->refresh(), $this->owner)['rows'])->firstWhere('threadId', $child->public_id);

    expect(ThreadPublicReviewData::for($child, $this->owner)['decider'])->toBe('Sam Reyes')
        ->and($row['publicTextDecider'])->toBe('Sam Reyes');
});

it('says one brief to review on the main row, and marks the sub-thread row for review', function () {
    $child = reviewChild($this->parent, $this->owner);
    $other = User::factory()->create();

    foreach ([$this->owner, $other] as $viewer) {
        $row = ThreadList::for($viewer, ThreadListFilter::Everyone);
        $main = collect([...$row['needsYou'], ...$row['threads']])->firstWhere('id', $this->parent->public_id);

        expect($main['children'][0]['reviewKind'])->toBe('brief');
    }

    $list = ThreadList::for($this->owner, ThreadListFilter::Everyone);

    expect($list['needsYou'][0]['needsYouLabel'])->toBe('1 brief to review');

    app(PublicTextChecks::class)->send(PublicTextCheck::query()->where('to_thread_id', $child->id)->sole(), "Helper\n\nMove the flag.", $this->owner);
    $after = ThreadList::for($this->owner, ThreadListFilter::Everyone);

    $mainAfter = collect([...$after['needsYou'], ...$after['threads']])->firstWhere('id', $this->parent->public_id);

    expect($mainAfter)->not->toBeNull()
        ->and($mainAfter['children'][0])->not->toHaveKey('reviewKind');
});

it('says how many briefs wait when several sub-threads wait for one', function () {
    reviewChild($this->parent, $this->owner);
    reviewChild($this->parent, $this->owner);

    expect(ThreadList::for($this->owner, ThreadListFilter::Everyone)['needsYou'][0]['needsYouLabel'])->toBe('2 briefs to review');
});

it('shows a waiting message on the sub-thread page that its push opens, without holding the composer', function () {
    $child = reviewChild($this->parent, $this->owner);
    app(PublicTextChecks::class)->send(PublicTextCheck::query()->where('to_thread_id', $child->id)->sole(), "Helper\n\nMove the flag.", $this->owner);
    app(PublicTextChecks::class)->ask($this->parent, $child, PublicTextCheckKind::Message, 'Also update the docs.');

    $this->actingAs($this->owner)->get("/threads/{$child->public_id}")->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('publicReview.checks.0.kind', 'message')
        ->where('request.status.label', 'Working'));
});

it('tells the owner of the main thread when the sub-thread has no requester', function () {
    test()->mock(ThreadPresence::class)->shouldReceive('isViewing')->andReturnFalse()->byDefault();
    FakePushEndpoint::install()->subscription($this->owner);
    Notification::fake();

    $child = app(ChildSpawner::class)->spawn($this->parent, 'helper', "Helper: move the flag.\nKeep it small.", ThreadKind::Implement, null, repo: 'acme/open', title: 'Helper');
    $child->forceFill(['created_by_user_id' => null])->save();
    $child->tasks()->update(['started_by_user_id' => null]);
    PublicTextCheck::query()->where('to_thread_id', $child->id)->delete();
    Notification::fake();

    app(PublicTextChecks::class)->ask($this->parent, $child, PublicTextCheckKind::Brief, "Helper\n\nMove the flag.");

    expect(Notification::sent($this->owner, ThreadPushNotification::class))->toHaveCount(1);
});

it('lets the phone app send or leave out a text from the review card', function () {
    expect(AppEmbedRoutes::ALLOWED)->toContain('threads.public-text.send', 'threads.public-text.leave-out');
});

it('tells the person who decides once, and not again for a revised brief', function () {
    Notification::fake();
    test()->mock(ThreadPresence::class)->shouldReceive('isViewing')->andReturnFalse()->byDefault();
    FakePushEndpoint::install()->subscription($this->owner);
    Notification::fake();

    $child = reviewChild($this->parent, $this->owner);
    $sent = fn () => Notification::sent($this->owner, ThreadPushNotification::class)->filter(fn (ThreadPushNotification $notification): bool => $notification->payload['event'] === 'needs_you');

    expect($sent())->toHaveCount(1)
        ->and($sent()->first()->payload['title'])->toBe('Brief to review')
        ->and($sent()->first()->payload['body'])->toBe('Helper')
        ->and($sent()->first()->payload['url'])->toBe("/threads/{$child->public_id}");

    app(PublicTextChecks::class)->ask($this->parent, $child, PublicTextCheckKind::Brief, "Helper\n\nA new version.");

    expect($sent())->toHaveCount(1);
});

it('files a thread whose brief waits under needs you in the status filter, the same way its status says', function () {
    $child = reviewChild($this->parent, $this->owner);
    $ids = fn (string $key) => ThreadRequestStatus::scope(Thread::query()->withoutGlobalScopes(), [$key])->pluck('id');

    expect($ids('needs_you'))->toContain($child->id)
        ->and($ids('working'))->not->toContain($child->id)
        ->and(ThreadRequestStatus::for($child)['label'])->toBe('Needs review');
});
