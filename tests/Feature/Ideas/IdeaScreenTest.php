<?php

use App\DataTransferObjects\YakToolCall;
use App\Enums\ThreadVisibility;
use App\Models\ActionRun;
use App\Models\Artifact;
use App\Models\ClaudeAccount;
use App\Models\LinearOauthConnection;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadLinearIssue;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\ThreadEventWindow;
use App\Services\Threads\YakToolRouter;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;

beforeEach(function (): void {
    Queue::fake();
    Storage::fake('artifacts');
    $this->mock(ThreadEventWindow::class)->shouldIgnoreMissing();
    Repository::workspace();
    $this->jane = User::factory()->create(['name' => 'Jane Cooper']);
    ClaudeAccount::factory()->create(['owner_user_id' => $this->jane->id, 'is_default' => true]);
    $this->idea = Thread::factory()->idea($this->jane)->create();
    $this->task = YakTask::factory()->success()->create(['thread_id' => $this->idea->id, 'repo' => $this->idea->repo, 'started_by_user_id' => $this->jane->id, 'pr_url' => null]);
    $this->share = function (string $name, string $content, ?Thread $thread = null): Artifact {
        $task = $thread === null ? $this->task : YakTask::factory()->success()->create(['thread_id' => $thread->id]);
        $file = Artifact::factory()->shared($name)->create(['yak_task_id' => $task->id]);
        Storage::disk('artifacts')->put((string) $file->disk_path, $content);

        return $file;
    };
    $this->pageOf = fn (string $name): ?array => collect($this->actingAs($this->jane)->get(route('threads.show', $this->idea))->viewData('page')['props']['sharedFiles'])->firstWhere('name', $name)['page'];
    $this->tickets = fn (): array => (array) $this->actingAs($this->jane)->get(route('threads.show', $this->idea))->viewData('page')['props']['idea']['tickets'];
    $this->makeTicket = fn (string $name = 'build.md', int $version = 1) => $this->actingAs($this->jane)->post(route('threads.linear-issues.create', $this->idea), ['version' => $version, 'file' => Artifact::query()->where('filename', $name)->value('public_id')]);
    $this->linkTicket = function (bool $isCreated = true, ?string $request = null): void {
        Http::fake(['api.linear.app/*' => Http::response(['data' => ['issue' => ['id' => 'issue-a', 'identifier' => 'ENG-123', 'title' => 'Dark invoices', 'createdAt' => now()->toIso8601String(), 'url' => 'https://linear.app/t/issue/ENG-123', 'team' => ['id' => 'team-1'], 'state' => ['name' => 'Todo', 'type' => 'unstarted'], 'assignee' => null]]])]);
        expect(app(YakToolRouter::class)->handle($this->idea, new YakToolCall('call-1', 'link_linear_issue', ['issue' => 'ENG-123', 'created' => $isCreated, ...($request === null ? [] : ['request' => $request])]))->isError)->toBeFalse();
    };
    $this->parts = fn (string $open): string => '<title>Where we are</title><section data-yak-part="decided"><h2>You decided</h2><ul><li>Blue <b>it is</b> (Jane)</li><li>Two themes<ul><li>dark</li></ul></li></ul></section>'
        . $open . '<section data-yak-part="looked"><ul><li><a href="https://example.com/a">A page</a></li><li><a href="javascript:alert(1)">Bad</a></li></ul></section><section data-yak-part="tested"><h2>Tested</h2><ul></ul></section>';
});

it('reads the four parts of where the idea stands, as plain text and web links', function (): void {
    ($this->share)('where-are-we.html', ($this->parts)('<section data-yak-part="open"><ul><li>What about &lt;print&gt;?</li></ul></section>'));

    expect(($this->pageOf)('where-are-we.html'))->toBe(['title' => 'Where we are', 'parts' => [
        'decided' => [['text' => 'Blue it is (Jane)', 'url' => null], ['text' => 'Two themesdark', 'url' => null]],
        'open' => [['text' => 'What about <print>?', 'url' => null]],
        'looked' => [['text' => 'A page', 'url' => 'https://example.com/a'], ['text' => 'Bad', 'url' => null]],
        'tested' => [],
    ], 'isGone' => false]);
});

it('shows a page without the agreed form as it is', function (string $open): void {
    ($this->share)('where-are-we.html', ($this->parts)($open));

    expect(($this->pageOf)('where-are-we.html')['parts'])->toBeNull();
})->with(['a part is missing' => [''], 'words beside a list' => ['<section data-yak-part="open"><h2>Still open</h2><p>One thing is large.</p><ul><li>The print view</li></ul></section>'], 'an endless list' => ['<section data-yak-part="open"><ul>' . str_repeat('<li>One more</li>', 201) . '</ul></section>'], 'words outside a list' => ['<section data-yak-part="open"><h2>Still open</h2><p>The print view.</p></section>']]);

it('says that the file of a page is gone, and tells other threads nothing of this', function (): void {
    $file = ($this->share)('sketch.html', '<title>  A   sketch </title>');
    expect(($this->pageOf)('sketch.html'))->toBe(['title' => 'A sketch', 'parts' => null, 'isGone' => false]);

    Storage::disk('artifacts')->delete((string) $file->disk_path);
    expect(($this->pageOf)('sketch.html')['isGone'])->toBeTrue();

    $thread = Thread::factory()->create(['owner_user_id' => $this->jane->id]);
    ($this->share)('report.html', '<title>Report</title>', $thread);
    $this->get(route('threads.show', $thread))->assertInertia(fn (AssertableInertia $page) => $page->missing('idea')->missing('sharedFiles.0.page')->where('sharedFiles.0.name', 'report.html'));
});

it('makes the ticket from exactly the text that the person has read', function (): void {
    LinearOauthConnection::factory()->create();
    ($this->share)('build.md', "# Dark invoices\n\nNeeds acme/app.");
    expect(($this->tickets)())->toBe([]);

    ($this->makeTicket)()->assertSessionMissing('error')->assertRedirect();

    $message = ThreadTurnMessage::query()->where('intent', 'create_idea_ticket')->sole();
    $prompt = (string) $message->taskRun?->prompt;
    expect($message->text)->toBe('Create a Linear ticket from the text of this idea.')
        ->and($prompt)->toMatch('/^(TEXT-\w{32})\n# Dark invoices\n\nNeeds acme\/app\.\n\1$/m')->not->toContain('An earlier try')
        ->and(($this->tickets)())->toBe(['build.md' => 'running']);

    // A second click while Yak works creates nothing more.
    ($this->makeTicket)()->assertSessionHas('error');
    expect(ThreadTurnMessage::query()->where('intent', 'create_idea_ticket')->count())->toBe(1);
});

it('looks for the ticket of the last try before it makes another one', function (): void {
    LinearOauthConnection::factory()->create();
    ($this->share)('build.md', 'Text');
    $this->travel(-5)->minutes();
    ($this->makeTicket)();
    $this->travelBack();
    TaskRun::query()->where('thread_id', $this->idea->id)->update(['turn_state' => 'completed']);
    $this->task->fresh()->update(['status' => 'success']);
    ActionRun::query()->delete();
    Thread::query()->whereKey($this->idea->id)->update(['lock_holder' => 'none']);
    expect(($this->tickets)())->toBe(['build.md' => 'missing']);

    // A ticket that a person links is not the result of the turn, and neither is an older one that Yak links later.
    ThreadLinearIssue::factory()->create(['thread_id' => $this->idea->id, 'linked_by_user_id' => $this->jane->id]);
    ($this->linkTicket)(isCreated: false);
    expect(($this->tickets)())->toBe(['build.md' => 'missing']);

    ($this->makeTicket)()->assertSessionMissing('error');
    expect((string) ThreadTurnMessage::query()->where('intent', 'create_idea_ticket')->latest('id')->first()?->taskRun?->prompt)->toContain('An earlier try may have created this ticket already. First search Linear');

    // The next try finds the ticket that is linked already.
    ($this->linkTicket)();
    expect(($this->tickets)())->toBe(['build.md' => 'linked']);
});

it('counts the ticket that Yak creates after a question or a held step ended the turn', function (): void {
    LinearOauthConnection::factory()->create();
    ($this->share)('build.md', 'Text');
    ($this->makeTicket)();
    TaskRun::query()->where('thread_id', $this->idea->id)->update(['turn_state' => 'completed']);
    expect(($this->tickets)())->toBe(['build.md' => 'missing']);

    ($this->linkTicket)();
    expect(($this->tickets)())->toBe(['build.md' => 'linked']);
});

it('gives the ticket to the build that Yak names while two builds wait', function (): void {
    LinearOauthConnection::factory()->create();

    foreach (['build-api.md', 'build-site.md'] as $name) {
        ($this->share)($name, 'Text');
        ($this->makeTicket)($name)->assertSessionMissing('error');
        TaskRun::query()->where('thread_id', $this->idea->id)->update(['turn_state' => 'completed']);
        $this->task->fresh()->update(['status' => 'success']);
        ActionRun::query()->delete();
        Thread::query()->whereKey($this->idea->id)->update(['lock_holder' => 'none']);
        $this->travel(5)->minutes();
    }

    ($this->linkTicket)(request: 'build-api.md');
    expect(($this->tickets)())->toMatchArray(['build-api.md' => 'linked', 'build-site.md' => 'missing']);
});

it('creates nothing from a text that the person has not read', function (?string $text, int $version, string $error): void {
    LinearOauthConnection::factory()->create();

    if ($text !== null) {
        ($this->share)('build.md', $text)->versions()->create(['version' => 2, 'size_bytes' => 4, 'content_hash' => 'a', 'created_at' => now()]);
    }

    ($this->makeTicket)(version: $version)->assertSessionHas('error', $error);
    expect(ThreadTurnMessage::query()->count())->toBe(0);
})->with([
    'no text' => [null, 1, 'The text for the ticket is not there yet.'],
    'a newer text' => ['Text', 1, 'The text changed since you opened it. Read it again first.'],
]);

it('creates no ticket under the limits of a public repository, or for a person who cannot see the idea', function (): void {
    LinearOauthConnection::factory()->create();
    ($this->share)('build.md', 'Text');
    Thread::query()->whereKey($this->idea->id)->update(['has_public_repo_limits' => true]);
    ($this->makeTicket)()->assertSessionHas('error', 'You cannot create tickets from this thread.');
    $this->actingAs(User::factory()->create())->post(route('threads.linear-issues.create', $this->idea), ['version' => 1])->assertNotFound();

    expect(ThreadTurnMessage::query()->count())->toBe(0)->and($this->idea->fresh()->visibility)->toBe(ThreadVisibility::Private);
});

it('keeps the tickets of two builds apart', function (): void {
    LinearOauthConnection::factory()->create();
    ($this->share)('build-api.md', 'The API');
    ($this->share)('build-site.md', 'The site');
    ($this->share)('builder.md', 'No request');
    $endTurn = function (): void {
        TaskRun::query()->where('thread_id', $this->idea->id)->update(['turn_state' => 'completed']);
        $this->task->fresh()->update(['status' => 'success']);
        ActionRun::query()->delete();
        Thread::query()->whereKey($this->idea->id)->update(['lock_holder' => 'none']);
    };

    $this->travel(-10)->minutes();
    ($this->makeTicket)('build-api.md')->assertSessionMissing('error');
    expect((string) ThreadTurnMessage::query()->latest('id')->first()?->taskRun?->prompt)->toContain('The API')->not->toContain('The site');
    $endTurn();
    $this->travel(5)->minutes();
    ($this->makeTicket)('build-site.md')->assertSessionMissing('error');
    ($this->linkTicket)();
    $endTurn();
    $this->travelBack();

    expect(($this->tickets)())->toBe(['build-site.md' => 'linked', 'build-api.md' => 'missing']);
    ($this->makeTicket)('builder.md')->assertSessionHas('error', 'The text for the ticket is not there yet.');
});
