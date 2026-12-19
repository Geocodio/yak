<?php

use App\Enums\AutomationEffectKind;
use App\Enums\ThreadStatus;
use App\Jobs\Automations\UndoAutomationEffectJob;
use App\Models\ActionRun;
use App\Models\Automation;
use App\Models\AutomationEffect;
use App\Models\AutomationRun;
use App\Models\Connection;
use App\Models\ConnectionCall;
use App\Models\ConnectionCredential;
use App\Models\GitHubInstallationToken;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Services\Automations\AutomationLedger;
use App\Services\Connections\ConnectionCaller;
use App\Services\Threads\ThreadCloser;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/../../../../Support/ConnectionHelpers.php';

beforeEach(function () {
    config(['yak.channels.github.installation_id' => 99]);
    $this->owner = User::factory()->create();
    $this->automation = Automation::factory()->active()->create(['created_by_user_id' => $this->owner->id]);
    $this->run = AutomationRun::factory()->create(['automation_id' => $this->automation->id]);
    $this->ledger = app(AutomationLedger::class);
});

function fakeGitHubToken(): void
{
    GitHubInstallationToken::factory()->create(['installation_id' => 99, 'token' => 'ghs_cached', 'expires_at' => now()->addHour()]);
}

it('queues the undo and makes no outside call in the request', function () {
    Queue::fake();
    Http::preventStrayRequests();
    $effect = $this->ledger->record($this->run, AutomationEffectKind::LabelAdded, 'pull_request', 'acme/widgets#7', ['label' => 'yak'], true);

    $this->actingAs($this->owner)->post(route('automations.effects.undo', [$this->automation, $effect]))->assertRedirect();

    Queue::assertPushed(UndoAutomationEffectJob::class, 1);
    expect(ActionRun::query()->where('kind', 'automation-effect.undo')->where('status', 'pending')->count())->toBe(1);

    $this->actingAs($this->owner)->post(route('automations.effects.undo', [$this->automation, $effect]));
    Queue::assertPushed(UndoAutomationEffectJob::class, 1);
});

it('refuses a person who may not change the automation and an effect of another automation', function () {
    Queue::fake();
    $effect = $this->ledger->record($this->run, AutomationEffectKind::LabelAdded, 'pull_request', 'acme/widgets#7', ['label' => 'yak'], true);
    $other = Automation::factory()->active()->create(['created_by_user_id' => $this->owner->id]);

    $this->actingAs(User::factory()->create())->post(route('automations.effects.undo', [$this->automation, $effect]))->assertForbidden();
    $this->actingAs($this->owner)->post(route('automations.effects.undo', [$other, $effect]))->assertNotFound();
    Queue::assertNothingPushed();
});

it('says what cannot be undone', function () {
    Queue::fake();

    foreach ([AutomationEffectKind::ConnectionCall, AutomationEffectKind::SlackPost, AutomationEffectKind::EmailSent] as $kind) {
        $effect = $this->ledger->record($this->run, $kind, 'x', 'y', [], false);

        $this->actingAs($this->owner)->from('/back')->post(route('automations.effects.undo', [$this->automation, $effect]))->assertRedirect('/back')->assertSessionHas('error', "This can't be undone.");
    }

    Queue::assertNothingPushed();
});

it('closes the thread that a run started', function () {
    $thread = Thread::factory()->create();
    $effect = $this->ledger->record($this->run, AutomationEffectKind::ThreadStarted, 'thread', $thread->public_id, [], true);
    $this->mock(ThreadCloser::class)->shouldReceive('close')->once()->withArgs(fn (Thread $closed) => $closed->is($thread));

    $this->actingAs($this->owner)->post(route('automations.effects.undo', [$this->automation, $effect]));

    expect($effect->refresh()->undone_at)->not->toBeNull()->and($effect->undone_by_user_id)->toBe($this->owner->id)
        ->and(ActionRun::query()->latest('id')->first()->status)->toBe('done');
});

it('closes an open pull request', function () {
    fakeGitHubToken();
    Http::fake(['api.github.com/repos/acme/widgets/pulls/7' => Http::response(['number' => 7, 'state' => 'closed', 'merged' => false])]);
    $effect = $this->ledger->record($this->run, AutomationEffectKind::PullRequestOpened, 'pull_request', 'acme/widgets#7', [], true);

    $this->actingAs($this->owner)->post(route('automations.effects.undo', [$this->automation, $effect]));

    Http::assertSent(fn ($request) => $request->method() === 'PATCH' && $request['state'] === 'closed');
    expect($effect->refresh()->undone_at)->not->toBeNull();
});

it('does not close a merged pull request', function () {
    fakeGitHubToken();
    Http::fake(['api.github.com/repos/acme/widgets/pulls/7' => Http::response(['number' => 7, 'state' => 'closed', 'merged' => true])]);
    $effect = $this->ledger->record($this->run, AutomationEffectKind::PullRequestOpened, 'pull_request', 'https://github.com/acme/widgets/pull/7', [], true);

    $this->actingAs($this->owner)->post(route('automations.effects.undo', [$this->automation, $effect]));

    $run = ActionRun::query()->latest('id')->first();
    expect($run->status)->toBe('failed')->and($run->message)->toContain('merged')->and($effect->refresh()->undone_at)->toBeNull();
});

it('does not call GitHub for a pull request that is merged in Yak', function () {
    Http::preventStrayRequests();
    $repository = Repository::factory()->create(['slug' => 'widgets', 'github_full_name' => 'acme/widgets']);
    ThreadRepository::factory()->withPullRequest(7, 'merged')->create(['thread_id' => Thread::factory()->create()->id, 'repo' => $repository->slug]);
    $effect = $this->ledger->record($this->run, AutomationEffectKind::PullRequestOpened, 'pull_request', 'acme/widgets#7', [], true);

    $this->actingAs($this->owner)->post(route('automations.effects.undo', [$this->automation, $effect]));

    expect(ActionRun::query()->latest('id')->first()->status)->toBe('failed')->and($effect->refresh()->undone_at)->toBeNull();
});

it('removes a label and treats a label that is gone as removed', function () {
    fakeGitHubToken();
    Http::fake(['api.github.com/repos/acme/widgets/issues/7/labels/needs%20review' => Http::response([], 404)]);
    $effect = $this->ledger->record($this->run, AutomationEffectKind::LabelAdded, 'pull_request', 'acme/widgets#7', ['label' => 'needs review'], true);

    $this->actingAs($this->owner)->post(route('automations.effects.undo', [$this->automation, $effect]));

    Http::assertSent(fn ($request) => $request->method() === 'DELETE' && str_ends_with($request->url(), '/issues/7/labels/needs%20review'));
    expect($effect->refresh()->undone_at)->not->toBeNull();
});

it('does not undo twice', function () {
    $effect = $this->ledger->record($this->run, AutomationEffectKind::LabelAdded, 'pull_request', 'acme/widgets#7', ['label' => 'yak'], true);
    $effect->forceFill(['undone_at' => now()])->save();

    expect($this->ledger->refusalToUndo($effect))->toBe('This was already undone.');
});

it('ties a connection call to its run and records a write in the ledger with the secrets removed', function () {
    resolveHostsPublicly();
    fakeMcpServer('Done');
    $connection = Connection::factory()->create(['slug' => 'tracker', 'name' => 'Tracker']);
    ConnectionCredential::factory()->create(['connection_id' => $connection->id, 'user_id' => null, 'secret' => ['token' => 'tok']]);
    $thread = Thread::factory()->create(['automation_run_id' => $this->run->id, 'status' => ThreadStatus::Open]);

    app(ConnectionCaller::class)->call($connection, null, 'save_issue', ['title' => 'Fix', 'api_key' => 'sk-secret-value'], $thread->id);
    app(ConnectionCaller::class)->call($connection, null, 'plain_call', [], null);

    $call = ConnectionCall::query()->where('tool', 'save_issue')->firstOrFail();
    $effect = AutomationEffect::query()->where('kind', AutomationEffectKind::ConnectionCall)->firstOrFail();

    expect($call->automation_run_id)->toBe($this->run->id)
        ->and(ConnectionCall::query()->where('tool', 'plain_call')->value('automation_run_id'))->toBeNull()
        ->and(AutomationEffect::query()->count())->toBe(1)
        ->and($effect->automation_run_id)->toBe($this->run->id)
        ->and($effect->subject_ref)->toBe('tracker.save_issue')
        ->and($effect->can_undo)->toBeFalse()
        ->and($effect->detail['input'])->toContain('[removed]')->not->toContain('sk-secret-value');
});
