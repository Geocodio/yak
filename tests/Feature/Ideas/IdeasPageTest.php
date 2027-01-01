<?php

use App\Enums\RepositoryPermission;
use App\Enums\RepositoryRole;
use App\Enums\ThreadVisibility;
use App\Enums\TurnState;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\Artifact;
use App\Models\ArtifactVersion;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadShare;
use App\Models\User;
use App\Models\YakTask;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->withoutVite();
    $this->travelTo('2026-03-02 09:30:00');
    $this->jane = User::factory()->create(['name' => 'Jane Cooper']);
    $this->priya = User::factory()->create(['name' => 'Priya Shah']);
});

/** The ideas page of a person, as the props name => value. */
function stackViewIdeasPageOf(User $person): array
{
    return test()->actingAs($person)->get(route('ideas'))->assertOk()->viewData('page')['props'];
}

it('says nothing but empty lists while there are no ideas', function () {
    Thread::factory()->create(['owner_user_id' => $this->jane->id]);

    $this->actingAs($this->jane)->get(route('ideas'))->assertInertia(fn (Assert $page) => $page->component('Ideas/Index')->where('awake', [])->where('ideas.data', [])->where('letGoCount', 0)->missing('letGo')->missing('hasAwakeIdea'));
});

it('shows a private idea and its count to nobody else, and a team idea with its owner', function () {
    Thread::factory()->idea($this->jane)->create(['title' => 'Offline maps']);
    Thread::factory()->idea($this->jane)->letGo()->create(['title' => 'Time zones']);
    Thread::factory()->idea($this->jane)->resting($this->jane, '2026-03-01')->create(['title' => 'Dark invoices']);
    Thread::factory()->idea($this->jane)->create(['title' => 'Bulk rename', 'visibility' => ThreadVisibility::Team]);
    $shared = Thread::factory()->idea($this->jane)->create(['title' => 'Faster search']);

    $page = stackViewIdeasPageOf($this->priya);
    expect(array_column($page['ideas']['data'], 'title'))->toBe(['Bulk rename'])
        ->and($page['ideas']['data'][0]['ownerName'])->toBe('Jane Cooper')
        ->and($page['awake'])->toBe([])
        ->and($page['letGoCount'])->toBe(0);
    foreach (['Offline maps', 'Time zones', 'Dark invoices', 'Faster search'] as $title) {
        expect(json_encode($page))->not->toContain($title);
    }
    $this->get(route('ideas'))->assertInertia(fn (Assert $page) => $page->reloadOnly('letGo', fn (Assert $reload) => $reload->where('letGo', [])));

    ThreadShare::factory()->create(['thread_id' => $shared->id, 'user_id' => $this->priya->id]);

    expect(array_column(stackViewIdeasPageOf($this->priya)['ideas']['data'], 'title'))->toContain('Faster search')
        ->and(stackViewIdeasPageOf($this->jane)['ideas']['data'][0]['ownerName'])->toBeNull()
        ->and(stackViewIdeasPageOf($this->jane)['letGoCount'])->toBe(1);
});

it('lists only main threads that are ideas', function () {
    $idea = Thread::factory()->idea($this->jane)->create(['title' => 'Offline maps']);
    Thread::factory()->child($idea)->create();
    Thread::factory()->create(['owner_user_id' => $this->jane->id]);

    expect(array_column(stackViewIdeasPageOf($this->jane)['ideas']['data'], 'title'))->toBe(['Offline maps']);
});

it('orders the ideas that woke up first, then by activity, then the resting ones', function () {
    $idea = fn (string $title, string $at): Thread => Thread::factory()->idea($this->jane)->create(['title' => $title, 'last_activity_at' => $at]);
    $idea('Old', '2026-02-01 10:00:00');
    $idea('Fresh', '2026-03-01 10:00:00');
    Thread::factory()->idea($this->jane)->resting($this->jane, '2026-04-01')->create(['title' => 'Resting', 'last_activity_at' => '2026-03-02 09:00:00']);
    Thread::factory()->idea($this->jane)->resting($this->jane)->create(['title' => 'Until opened', 'last_activity_at' => '2026-02-20 09:00:00']);
    Thread::factory()->idea($this->jane)->resting($this->jane, '2026-03-02')->create(['title' => 'Awake', 'last_activity_at' => '2026-01-01 09:00:00']);

    $page = stackViewIdeasPageOf($this->jane);

    expect(array_column($page['awake'], 'title'))->toBe(['Awake'])
        ->and(array_column($page['ideas']['data'], 'title'))->toBe(['Fresh', 'Old', 'Resting', 'Until opened'])
        ->and($page['ideas']['data'][2])->toMatchArray(['state' => 'resting', 'rest' => ['until' => '2026-04-01', 'since' => '2026-03-02T09:30:00+00:00', 'isMine' => true, 'byName' => null]]);
});

it('pages through many ideas', function () {
    Thread::factory()->idea($this->jane)->count(30)->create();

    expect(stackViewIdeasPageOf($this->jane)['ideas']['data'])->toHaveCount(24);
    $this->get(route('ideas', ['page' => 2]))->assertInertia(fn (Assert $page) => $page->has('ideas.data', 6));
});

it('shows the newest cover, and a new address for a new version', function () {
    $idea = Thread::factory()->idea($this->jane)->create();
    $task = YakTask::factory()->create(['thread_id' => $idea->id]);
    Artifact::factory()->shared('report.html')->create(['yak_task_id' => $task->id]);
    Artifact::factory()->shared('idea-cover.png')->create(['yak_task_id' => $task->id]);
    $cover = Artifact::factory()->shared('idea-cover.png')->create(['yak_task_id' => YakTask::factory()->create(['thread_id' => $idea->id])->id]);

    expect(stackViewIdeasPageOf($this->jane)['ideas']['data'][0]['coverUrl'])->toBe("/files/{$cover->public_id}/raw?v=1");

    ArtifactVersion::query()->create(['artifact_id' => $cover->id, 'version' => 2, 'size_bytes' => 10, 'content_hash' => sha1('2'), 'created_at' => now()]);

    expect(stackViewIdeasPageOf($this->jane)['ideas']['data'][0]['coverUrl'])->toBe("/files/{$cover->public_id}/raw?v=2");
});

it('keeps the cover out of the files of the idea, also when it is saved again', function () {
    $idea = Thread::factory()->idea($this->jane)->create();
    $task = YakTask::factory()->create(['thread_id' => $idea->id]);
    $cover = Artifact::factory()->shared('idea-cover.png')->create(['yak_task_id' => $task->id]);
    $names = fn (): array => array_column($this->actingAs($this->jane)->get(route('threads.show', $idea))->assertOk()->viewData('page')['props']['sharedFiles'], 'name');

    // A turn that saved only the cover shows no file at all.
    expect($names())->toBe([]);

    Artifact::factory()->shared('maps.html')->create(['yak_task_id' => $task->id]);
    ArtifactVersion::query()->create(['artifact_id' => $cover->id, 'version' => 2, 'size_bytes' => 10, 'content_hash' => sha1('2'), 'created_at' => now()]);
    expect($names())->toBe(['maps.html'])
        ->and(stackViewIdeasPageOf($this->jane)['ideas']['data'][0]['coverUrl'])->toBe("/files/{$cover->public_id}/raw?v=2");

    // In any other thread a file of that name is a file like the others.
    $idea->update(['is_idea' => false]);
    expect($names())->toBe(['idea-cover.png', 'maps.html']);
});

it('says that Yak works on an idea and that one asks something', function () {
    $working = Thread::factory()->idea($this->jane)->create(['title' => 'Working', 'last_activity_at' => now()]);
    TaskRun::factory()->create(['thread_id' => $working->id, 'yak_task_id' => YakTask::factory()->create(['thread_id' => $working->id])->id, 'turn_state' => TurnState::Running]);
    Thread::factory()->idea($this->jane)->create(['title' => 'Asking', 'last_activity_at' => now()->subHour(), 'visibility' => ThreadVisibility::Team, 'open_questions' => [['id' => 'q1', 'userId' => $this->jane->id, 'runId' => null, 'questions' => [['text' => 'Which one?', 'options' => []]]]]]);

    expect(stackViewIdeasPageOf($this->jane)['ideas']['data'])->sequence(
        fn ($idea) => $idea->toMatchArray(['title' => 'Working', 'isWorking' => true, 'asks' => null]),
        fn ($idea) => $idea->toMatchArray(['title' => 'Asking', 'isWorking' => false, 'asks' => 'Asks you']),
    )->and(stackViewIdeasPageOf($this->priya)['ideas']['data'][0]['asks'])->toBe('Asks Jane');
});

it('keeps the number of queries the same for more ideas', function () {
    $count = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        test()->actingAs($this->jane)->get(route('ideas'), ['X-Inertia' => 'true', 'X-Inertia-Partial-Component' => 'Ideas/Index', 'X-Inertia-Partial-Data' => 'ideas,awake', 'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request())])->assertOk();

        return count(DB::getQueryLog());
    };
    Thread::factory()->idea($this->jane)->count(2)->create();
    $few = $count();
    Thread::factory()->idea($this->jane)->count(15)->create();

    expect($count())->toBe($few);
});

it('leaves out a team idea whose repository the person cannot open', function () {
    askGitHubWhoOpensRepositories();
    letOpen(Repository::factory()->create(['slug' => 'acme/secret']), RepositoryPermission::Write, $this->jane);
    letOpen(Repository::workspace(), RepositoryPermission::Write, $this->jane, $this->priya);
    Thread::factory()->idea($this->jane)->create(['title' => 'Offline maps', 'visibility' => ThreadVisibility::Team])
        ->repositories()->create(['repo' => 'acme/secret', 'role' => RepositoryRole::Context, 'sandbox_path' => '/home/yak/repos/secret']);

    expect(array_column(stackViewIdeasPageOf($this->jane)['ideas']['data'], 'title'))->toBe(['Offline maps'])
        ->and(stackViewIdeasPageOf($this->priya)['ideas']['data'])->toBe([]);
});
