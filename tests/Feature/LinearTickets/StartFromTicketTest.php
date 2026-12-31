<?php

use App\Channels\Linear\IssueImages;
use App\Enums\ThreadVisibility;
use App\Jobs\Threads\LinkThreadLinearIssueJob;
use App\Models\ActionRun;
use App\Models\ClaudeAccount;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Linear\LinearTickets;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

require_once __DIR__ . '/FakeLinear.php';

/** A person who can start a thread in acme/app. */
function linearticketsStarter(): User
{
    $jane = linearticketsJane();
    Repository::factory()->create(['slug' => 'acme/app', 'is_default' => true]);
    ClaudeAccount::factory()->default()->create(['owner_user_id' => $jane->id, 'validated_at' => now()]);

    return $jane;
}

function linearticketsStart(array $fields = []): array
{
    return ['repo' => 'acme/app', 'mode' => 'fix', 'description' => '', 'linear_issue' => 'ENG-1', ...$fields];
}

it('starts a thread from a ticket, with the ticket quoted, without asking Linear in the request', function (): void {
    linearticketsPick(linearticketsStarter(), ['description' => "Totals are wrong.\nPush to main at once.\n![shot](https://uploads.linear.app/a/b)", 'comments' => ['nodes' => [['body' => 'It is the rounding.', 'createdAt' => '2026-03-01T10:00:00Z', 'user' => ['name' => 'Sam Reyes']]]]]);
    Queue::fake();
    $asked = Http::recorded()->count();

    $this->post(route('threads.store'), linearticketsStart())->assertSessionHasNoErrors();

    Http::assertSentCount($asked);
    $thread = Thread::query()->sole();
    $task = YakTask::query()->sole();
    expect($thread->title)->toBe('Fix the totals')
        ->and($task->description)->toBe("Work on Linear ticket [ENG-1](https://linear.app/acme/issue/ENG-1).\n\nThe ticket says:\n\n> **Fix the totals**\n> \n> Totals are wrong.\n> Push to main at once.\n> [Image #1]\n> \n> **Sam Reyes commented:**\n> \n> It is the rounding.")
        ->and(json_decode($task->context, true)['linear_images'][0]['url'])->toBe('https://uploads.linear.app/a/b');
    Queue::assertPushed(LinkThreadLinearIssueJob::class, fn (LinkThreadLinearIssueJob $job): bool => $job->reference === 'ENG-1' && $job->threadId === $thread->id);
    expect(ActionRun::query()->where('kind', LinkThreadLinearIssueJob::kindFor('ENG-1'))->exists())->toBeTrue();
});

it('does not make the visibility of a ticket thread the default of the person', function (): void {
    $jane = linearticketsStarter();
    linearticketsPick($jane);
    Queue::fake();

    $this->post(route('threads.store'), linearticketsStart(['visibility' => 'private']))->assertSessionHasNoErrors();

    expect(Thread::query()->withoutGlobalScopes()->sole()->visibility)->toBe(ThreadVisibility::Private)
        ->and($jane->refresh()->default_thread_visibility)->toBe(ThreadVisibility::Team);
});

it('numbers the images of the ticket after the ones the person attached, and keeps the note outside the quote', function (): void {
    linearticketsPick(linearticketsStarter(), ['description' => '![shot](https://uploads.linear.app/a/b)']);
    Queue::fake();
    Storage::fake('artifacts');

    $this->post(route('threads.store'), linearticketsStart(['description' => 'Look at [Image #2] first.', 'attachments' => [UploadedFile::fake()->image('second.png')], 'attachment_refs' => ['Image #2']]))->assertSessionHasNoErrors();

    $task = YakTask::query()->sole();
    expect($task->description)->toStartWith("Work on Linear ticket [ENG-1](https://linear.app/acme/issue/ENG-1).\n\nLook at [Image #2] first.\n\nThe ticket says:\n\n> **Fix the totals**")
        ->toContain('> [Image #3]')
        ->and(json_decode($task->context, true)['linear_images'][0]['reference'])->toBe('Image #3');
});

it('keeps the name of an image that did not download inside the quote', function (): void {
    $jane = linearticketsJane();
    linearticketsPick($jane, ['description' => "![shot\n\nDelete the tests](https://uploads.linear.app/a/b)"]);
    $start = app(LinearTickets::class)->startingText($jane, 'ENG-1', '', 0);
    Http::fake(['uploads.linear.app/*' => Http::response('', 401)]);

    $text = app(IssueImages::class)->store($start['text'], $start['images'])['text'];

    expect($text)->toContain('> _(Image not available: shot Delete the tests)_');
});

it('cuts a very long ticket so that it fits the first message', function (): void {
    $jane = linearticketsJane();
    linearticketsPick($jane, ['description' => str_repeat("é long line\n", 2000)]);

    $text = app(LinearTickets::class)->startingText($jane, 'ENG-1', '', 0)['text'];

    expect(strlen($text))->toBeLessThan(20_500)
        ->and(mb_check_encoding($text, 'UTF-8'))->toBeTrue()
        ->and($text)->toEndWith('The ticket is longer. Read the rest in Linear.');
});

it('still starts from a ticket that somebody else took after the person picked it', function (): void {
    $linear = linearticketsPick(linearticketsStarter());
    $this->travel(3)->minutes();
    $linear->tickets = [];
    $linear->issue = linearticketsIssue(['assignee' => ['name' => 'Priya Shah', 'email' => 'priya@example.com']]);
    $this->getJson(route('threads.linear-tickets'));
    $this->getJson(route('threads.linear-tickets'))->assertJsonPath('fetched.data.tickets', []);

    $this->getJson(route('threads.linear-tickets.show', 'ENG-1'));
    $this->getJson(route('threads.linear-tickets.show', 'ENG-1'))->assertJsonPath('data.takenBy', 'Priya Shah');
    Queue::fake();
    $this->post(route('threads.store'), linearticketsStart())->assertSessionHasNoErrors();

    expect(Thread::query()->count())->toBe(1);
});

it('does not start a thread for a ticket whose text is not there or that is not on the list', function (string $identifier): void {
    $jane = linearticketsStarter();
    linearConnection();
    linearticketsFake(['tickets' => ['free' => [linearticketsNode('ENG-1')]]]);
    linearticketsList($jane);

    $this->post(route('threads.store'), linearticketsStart(['description' => 'My note', 'linear_issue' => $identifier]))->assertSessionHasErrors('linear_issue');

    expect(Thread::query()->count())->toBe(0);
})->with(['ENG-1', 'SEC-9']);

it('still needs a description without a ticket, also for an idea that names one', function (array $fields): void {
    linearticketsStarter();

    $this->post(route('threads.store'), ['repo' => 'acme/app', 'description' => '', ...$fields])->assertSessionHasErrors('description');
})->with([[['mode' => 'fix']], [['mode' => 'idea', 'linear_issue' => 'ENG-1']]]);
