<?php

use App\Enums\DeploymentStatus;
use App\Enums\TaskMode;
use App\Models\BranchDeployment;
use App\Models\Device;
use App\Models\PrReview;
use App\Models\PrReviewComment;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use Illuminate\Support\Facades\Auth;
use Inertia\Testing\AssertableInertia;

beforeEach(fn () => $this->withoutVite());

/**
 * @return array{user: User, device: Device, session: array<string, mixed>, deployment: BranchDeployment}
 */
function embedPagesWorld(): array
{
    [$user, $device] = embedPhone();
    $deployment = BranchDeployment::factory()->create(['status' => DeploymentStatus::Running, 'branch_name' => 'yak/retry-uploads']);
    $review = PrReview::factory()->create(['repo' => 'example/web.app', 'pr_number' => 17]);
    PrReviewComment::factory()->create(['pr_review_id' => $review->id]);

    return ['user' => $user, 'device' => $device, 'session' => embedSessionData($user, $device), 'deployment' => $deployment];
}

it('renders each page read-only with the props of the web page and polls on its own address', function (string $embedUri, string $webUri, string $component, ?string $polled) {
    ['user' => $user, 'deployment' => $deployment, 'session' => $session] = embedPagesWorld();
    $embedUri = str_replace('{deployment}', $deployment->public_id, $embedUri);
    $webUri = str_replace('{deployment}', $deployment->public_id, $webUri);

    actingAsEmbed($session);
    $response = $this->get($embedUri)->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->component($component)
        ->where('embed', ['bridge' => 1])
        ->where('auth.user.id', $user->id)
        ->where('threadList', null)
        ->where('operationsPanel', null));
    ['props' => $embed, 'version' => $version] = $response->viewData('page');

    if ($polled !== null) {
        actingAsEmbed($session);
        $this->get($embedUri, ['X-Inertia' => 'true', 'X-Inertia-Version' => $version, 'X-Inertia-Partial-Component' => $component, 'X-Inertia-Partial-Data' => $polled])
            ->assertOk()->assertHeader('X-Inertia', 'true');
    }

    Auth::forgetGuards();
    $this->flushSession()->flushHeaders();
    $web = $this->actingAs($user)->get($webUri)->assertOk()->viewData('page')['props'];

    // A paginated prop carries its own address, which differs by design; its rows must not.
    foreach (['deployments.data', 'deployment', 'filters', 'comments.data', 'stats', 'pr', 'runs', 'logs'] as $key) {
        expect(data_get($embed, $key))->toEqual(data_get($web, $key), $key);
    }

    if ($component === 'Deployments/Show') {
        expect($embed)->toHaveKey('deployment')->not->toHaveKeys(['manifest', 'hibernation', 'shareLink', 'mintedUrl'])
            ->and($web)->toHaveKeys(['manifest', 'hibernation', 'shareLink']);
    }
})->with([
    'deployments' => ['/app/embed/deployments', '/deployments', 'Deployments/Index', 'deployments'],
    'deployment' => ['/app/embed/deployments/{deployment}', '/deployments/{deployment}', 'Deployments/Show', 'logs'],
    'pr reviews' => ['/app/embed/pr-reviews', '/pr-reviews', 'PrReviews/Index', null],
    'pr review' => ['/app/embed/pr-reviews/example/web.app/17', '/pr-reviews/for/example/web.app/17', 'PrReviews/ForPr', 'runs'],
]);

it('answers 401 on each page without a session and to a normal web session', function () {
    ['user' => $user, 'deployment' => $deployment] = embedPagesWorld();
    $uris = ['/app/embed/deployments', "/app/embed/deployments/{$deployment->public_id}", '/app/embed/pr-reviews', '/app/embed/pr-reviews/example/web.app/17'];

    foreach ($uris as $uri) {
        $this->get($uri)->assertUnauthorized();
    }

    $this->actingAs($user);
    foreach ($uris as $uri) {
        $this->get($uri)->assertUnauthorized();
    }
});

it('answers 404 for an unknown deployment and shows a deployment to every phone user', function () {
    ['deployment' => $deployment, 'session' => $session] = embedPagesWorld();
    [, $otherDevice] = embedPhone();

    actingAsEmbed($session);
    $this->get('/app/embed/deployments/zzzzzzzz')->assertNotFound();

    // The web has no per-person rule for these pages, so none is added for the embed.
    $this->flushSession();
    actingAsEmbed(embedSessionData($otherDevice->user, $otherDevice));
    $this->get("/app/embed/deployments/{$deployment->public_id}")->assertOk();
});

it('binds a code to an embed page and refuses a near miss', function () {
    [, , $headers] = embedPhone();
    $this->postJson('/api/app/v1/web-session', ['path' => '/app/embed/pr-reviews#x'], $headers)->assertStatus(422);
    $code = mintEmbedCode($headers, '/app/embed/pr-reviews/my-repo/17');

    Auth::forgetGuards();
    $this->flushHeaders()->withHeaders(['User-Agent' => EMBED_USER_AGENT])->post('http://localhost/app/embed/session', ['code' => $code])
        ->assertStatus(303)->assertRedirect('http://localhost/app/embed/pr-reviews/my-repo/17');
});

it('links a repository slug without a slash to a review page that renders', function () {
    ['session' => $session] = embedPagesWorld();
    $review = PrReview::factory()->create(['repo' => 'my-repo', 'pr_number' => 17, 'pr_url' => 'https://github.com/example/my-repo/pull/17']);
    PrReviewComment::factory()->create(['pr_review_id' => $review->id]);

    actingAsEmbed($session);
    $rows = $this->get('/app/embed/pr-reviews?repo=my-repo')->assertOk()->viewData('page')['props']['comments']['data'];
    expect($rows[0]['repoSlug'])->toBe('my-repo');

    actingAsEmbed($session);
    $this->get("/app/embed/pr-reviews/my-repo/{$rows[0]['prNumber']}")->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->component('PrReviews/ForPr')->where('pr.repoSlug', 'my-repo'));
});

it('hides a deployment, a review and a run log of another person\'s private thread', function () {
    ['user' => $user, 'session' => $session, 'deployment' => $visible] = embedPagesWorld();
    $hiddenThread = privateThreadOf(User::factory()->create());
    $hiddenTask = YakTask::factory()->create(['thread_id' => $hiddenThread->id, 'mode' => TaskMode::Fix]);
    $hiddenDeployment = BranchDeployment::factory()->create(['yak_task_id' => $hiddenTask->id]);
    $hiddenReview = PrReview::factory()->create(['yak_task_id' => $hiddenTask->id, 'repo' => 'example/secret', 'pr_number' => 31]);
    PrReviewComment::factory()->create(['pr_review_id' => $hiddenReview->id]);
    $thread = Thread::factory()->create(['created_by_user_id' => $user->id, 'owner_user_id' => $user->id]);
    $run = fn (Thread $owner, int $number): YakTask => YakTask::factory()->create([
        'thread_id' => $owner->id, 'mode' => TaskMode::Review, 'repo' => 'example/web.app',
        'pr_number' => $number, 'pr_url' => "https://github.com/example/web.app/pull/{$number}",
    ]);
    $log = fn (YakTask $task): string => "/pr-reviews/for/example/web.app/17/runs/{$task->public_id}/log";

    actingAsEmbed($session);
    $ids = collect($this->get('/app/embed/deployments?status=all')->assertOk()->viewData('page')['props']['deployments']['data'])->pluck('id');
    expect($ids)->toContain($visible->public_id)->not->toContain($hiddenDeployment->public_id);

    actingAsEmbed($session);
    $this->get("/app/embed/deployments/{$hiddenDeployment->public_id}")->assertNotFound();

    actingAsEmbed($session);
    $repos = collect($this->get('/app/embed/pr-reviews')->assertOk()->viewData('page')['props']['comments']['data'])->pluck('repoSlug');
    expect($repos)->not->toContain('example/secret');

    actingAsEmbed($session);
    $this->get($log($run($thread, 17)))->assertOk();
    actingAsEmbed($session);
    $this->get($log($run($thread, 18)))->assertNotFound();
    actingAsEmbed($session);
    $this->get($log($run($hiddenThread, 17)))->assertNotFound();
});
