<?php

use App\Enums\ThreadShareMode;
use App\Models\Artifact;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Repositories\RepositoryPeople;
use App\Services\Threads\ThreadSharing;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    Mail::fake();
    Storage::fake('artifacts');
    $this->owner = User::factory()->create(['name' => 'Dana Reyes']);
    $this->person = User::factory()->create(['name' => 'Sam Okafor']);
    $this->thread = Thread::factory()->private($this->owner)->create(['title' => 'Quarterly pricing notes']);
    $this->task = YakTask::factory()->success()->create(['thread_id' => $this->thread->id, 'repo' => $this->thread->repo]);
    Artifact::factory()->create(['yak_task_id' => $this->task->id, 'filename' => 'research.html', 'disk_path' => 'research.html']);
    $this->shared = Artifact::factory()->create(['yak_task_id' => $this->task->id, 'role' => Artifact::SHARED_ROLE, 'filename' => 'report.html', 'disk_path' => 'report.html']);
    Storage::disk('artifacts')->put('research.html', 'research');
    Storage::disk('artifacts')->put('report.html', 'report');
    $this->links = [
        route('artifacts.viewer', [$this->task, 'research.html']),
        route('artifacts.show', [$this->task, 'research.html']),
        route('shared-files.show', $this->shared->public_id),
    ];
    $this->actingAs($this->person);
});

test('a link to a file in a private thread names the owner and nothing about the thread', function () {
    foreach ($this->links as $link) {
        $response = $this->get($link)->assertForbidden()->assertInertia(fn (Assert $page) => $page
            ->component('Threads/Unavailable')
            ->where('subject', 'file')
            ->where('state', 'private')
            ->where('threadId', $this->thread->public_id)
            ->where('owner.name', 'Dana Reyes')
            ->where('request', 'none'));

        expect($response->getContent())->not->toContain('Quarterly pricing notes');
    }
});

test('sharing the thread opens its files', function (ThreadShareMode $mode) {
    app(ThreadSharing::class)->apply($this->thread, $this->owner, $mode, $mode === ThreadShareMode::People ? [$this->person->id] : []);

    foreach ($this->links as $link) {
        $this->get($link)->assertOk();
    }
})->with([ThreadShareMode::Everyone, ThreadShareMode::People]);

test('a request from a file link returns to the file, which loads in full once access is given', function () {
    $link = $this->links[0];

    $this->from($link)->post(route('threads.access-requests.store', $this->thread->public_id))->assertRedirect($link);
    $this->get($link)->assertForbidden()->assertInertia(fn (Assert $page) => $page->where('request', 'pending'));

    $poll = ['X-Inertia' => 'true', 'X-Inertia-Version' => $this->get($link)->inertiaPage()['version']];

    foreach ($this->links as $link) {
        $this->get($link, $poll)->assertForbidden()->assertHeader('X-Inertia', 'true')->assertHeaderMissing('X-Inertia-Location');
    }

    app(ThreadSharing::class)->apply($this->thread, $this->owner, ThreadShareMode::People, [$this->person->id]);

    foreach ($this->links as $link) {
        $this->get($link, $poll)->assertStatus(409)->assertHeader('X-Inertia-Location', $link);
    }
});

test('a file that does not exist, or whose repository the person cannot open, is missing', function () {
    $isMissing = fn (Assert $page) => $page->where('subject', 'file')->where('state', 'missing')->where('owner', null);

    $this->get(route('artifacts.viewer', [$this->task, 'other.html']))->assertNotFound()->assertInertia($isMissing);
    $this->get("/artifacts/{$this->task->id}/viewer/research.html")->assertNotFound()->assertInertia($isMissing);

    $this->mock(RepositoryPeople::class)->shouldIgnoreMissing()->shouldReceive('canSeeThread')->andReturnFalse();
    $this->get($this->links[2])->assertNotFound()->assertInertia($isMissing);
});

test('images, JSON calls and frames keep the plain 404', function (array $headers) {
    $this->get($this->links[1], $headers)->assertNotFound()->assertDontSee('Dana Reyes');
})->with([
    'image' => [['Accept' => 'image/avif,image/webp,*/*;q=0.8']],
    'JSON' => [['Accept' => 'application/json']],
    'frame' => [['Sec-Fetch-Dest' => 'iframe']],
]);

test('any other address that leads nowhere gets the not-found page', function (string $path) {
    $this->get($path)->assertNotFound()->assertInertia(fn (Assert $page) => $page
        ->component('Threads/Unavailable')
        ->where('subject', 'page')
        ->where('state', 'missing'));
})->with(['unknown address' => '/no/such/page', 'unknown repository' => '/repos/no-such-repo/edit']);

test('guests and the client APIs keep the plain 404', function () {
    $this->get('/api/app/v1/no-such-endpoint', ['Accept' => 'text/html'])->assertNotFound()->assertJson(['error' => 'not_found']);

    auth()->logout();
    $this->get('/no/such/page')->assertNotFound()->assertDontSee('Threads/Unavailable');
    $this->get($this->links[0])->assertRedirect(route('login'));
});
