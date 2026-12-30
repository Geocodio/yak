<?php

use App\Enums\AutomationEffectKind;
use App\Enums\ThreadStatus;
use App\Exceptions\ThreadActionRefused;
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
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/../../../Support/ConnectionHelpers.php';

require_once __DIR__ . '/../BuiltIns/cases.php';

function ledgerAreaGitHubToken(): void
{
    GitHubInstallationToken::factory()->create(['installation_id' => 99, 'token' => 'ghs_cached', 'expires_at' => now()->addHour()]);
}

/** Records an undoable effect, has the owner ask to undo it (the job runs at once) and returns both. */
function ledgerAreaUndo(object $test, AutomationEffectKind $kind, string $reference, array $detail = []): array
{
    $effect = $test->ledger->record($test->run, $kind, 'x', $reference, $detail, true);
    $test->actingAs($test->owner)->post(route('automations.effects.undo', [$test->automation, $effect]));

    return [$effect->refresh(), ActionRun::query()->latest('id')->firstOrFail()];
}

it('keeps a ledger of what runs did and undoes what can be undone', function (): void {
    builtInsAreaCases($this, [
        'queues the undo once and makes no outside call in the request' => [function (): void {
            Queue::fake();
            $effect = $this->ledger->record($this->run, AutomationEffectKind::LabelAdded, 'pull_request', 'acme/widgets#7', ['label' => 'yak'], true);

            $this->actingAs($this->owner)->post(route('automations.effects.undo', [$this->automation, $effect]))->assertRedirect();
            $this->post(route('automations.effects.undo', [$this->automation, $effect]));

            Queue::assertPushed(UndoAutomationEffectJob::class, 1);
            expect(ActionRun::query()->where('kind', 'automation-effect.undo')->where('status', 'pending')->count())->toBe(1);
        }],

        'refuses a person who may not change the automation and an effect of another automation' => [function (): void {
            Queue::fake();
            $effect = $this->ledger->record($this->run, AutomationEffectKind::LabelAdded, 'pull_request', 'acme/widgets#7', ['label' => 'yak'], true);
            $other = Automation::factory()->active()->create(['created_by_user_id' => $this->owner->id]);

            $this->actingAs(User::factory()->create())->post(route('automations.effects.undo', [$this->automation, $effect]))->assertForbidden();
            $this->actingAs($this->owner)->post(route('automations.effects.undo', [$other, $effect]))->assertNotFound();
            Queue::assertNothingPushed();
        }],

        'says what cannot be undone' => [function (AutomationEffectKind $kind, bool $canUndo, bool $isUndone, string $sentence): void {
            Queue::fake();
            $effect = $this->ledger->record($this->run, $kind, 'x', 'y', [], $canUndo);
            $effect->forceFill(['undone_at' => $isUndone ? now() : null])->save();

            $this->actingAs($this->owner)->from('/back')->post(route('automations.effects.undo', [$this->automation, $effect]))->assertRedirect('/back')->assertSessionHas('error', $sentence);

            Queue::assertNothingPushed();
            expect(fn () => $this->ledger->undo($effect, $this->owner))->toThrow(ThreadActionRefused::class, $sentence);
        }, [
            'a connection call' => [AutomationEffectKind::ConnectionCall, false, false, "This can't be undone."],
            'a Slack post marked undoable' => [AutomationEffectKind::SlackPost, true, false, "This can't be undone."],
            'an email' => [AutomationEffectKind::EmailSent, false, false, "This can't be undone."],
            'a label that cannot be undone' => [AutomationEffectKind::LabelAdded, false, false, "This can't be undone."],
            'undone already' => [AutomationEffectKind::LabelAdded, true, true, 'This was already undone.'],
        ]],

        'closes the thread that a run started' => [function (): void {
            $thread = Thread::factory()->create();
            $this->mock(ThreadCloser::class)->shouldReceive('close')->once()->withArgs(fn (Thread $closed): bool => $closed->is($thread));

            [$effect, $action] = ledgerAreaUndo($this, AutomationEffectKind::ThreadStarted, $thread->public_id);

            expect($effect)->undone_at->not->toBeNull()->undone_by_user_id->toBe($this->owner->id)->and($action->status)->toBe('done');
        }],

        'closes an open pull request, and not a merged one' => [function (string $reference, bool $isMerged): void {
            ledgerAreaGitHubToken();
            Http::fake(['api.github.com/repos/acme/widgets/pulls/7' => Http::response(['number' => 7, 'state' => 'closed', 'merged' => $isMerged])]);

            [$effect, $action] = ledgerAreaUndo($this, AutomationEffectKind::PullRequestOpened, $reference);

            Http::assertSent(fn (Request $request): bool => $request->method() === 'PATCH' && $request['state'] === 'closed');
            expect($effect->undone_at === null)->toBe($isMerged)->and($action->status)->toBe($isMerged ? 'failed' : 'done');

            if ($isMerged) {
                expect($action->message)->toContain('merged');
            }
        }, [
            'open' => ['acme/widgets#7', false],
            'merged on GitHub' => ['https://github.com/acme/widgets/pull/7', true],
        ]],

        'fails without a call to GitHub when Yak cannot undo' => [function (AutomationEffectKind $kind, string $reference, array $detail, int $installation, string $sentence): void {
            config(['yak.channels.github.installation_id' => $installation]);
            $repository = Repository::factory()->create(['slug' => 'widgets', 'github_full_name' => 'acme/widgets']);
            ThreadRepository::factory()->withPullRequest(8, 'merged')->create(['thread_id' => Thread::factory()->create()->id, 'repo' => $repository->slug]);

            [$effect, $action] = ledgerAreaUndo($this, $kind, $reference, $detail);

            expect($effect->undone_at)->toBeNull()->and($action->status)->toBe('failed')->and($action->message)->toContain($sentence);
            Http::assertNothingSent();
        }, [
            'a pull request merged in Yak' => [AutomationEffectKind::PullRequestOpened, 'acme/widgets#8', [], 99, 'merged'],
            'a thread that is gone' => [AutomationEffectKind::ThreadStarted, 'nothing', [], 99, 'Yak cannot find this thread any more.'],
            'no pull request in the reference' => [AutomationEffectKind::PullRequestOpened, 'nonsense', [], 99, 'Yak cannot find this pull request.'],
            'a label without a name' => [AutomationEffectKind::LabelAdded, 'acme/widgets#9', [], 99, "This can't be undone."],
            'GitHub is not connected' => [AutomationEffectKind::LabelAdded, 'acme/widgets#9', ['label' => 'yak'], 0, 'GitHub is not connected'],
        ]],

        'removes a label and treats a label that is gone as removed' => [function (): void {
            ledgerAreaGitHubToken();
            Http::fake(['api.github.com/repos/acme/widgets/issues/7/labels/needs%20review' => Http::response([], 404)]);

            [$effect] = ledgerAreaUndo($this, AutomationEffectKind::LabelAdded, 'acme/widgets#7', ['label' => 'needs review']);

            Http::assertSent(fn (Request $request): bool => $request->method() === 'DELETE' && str_ends_with($request->url(), '/issues/7/labels/needs%20review'));
            expect($effect->undone_at)->not->toBeNull();
        }],

        'hides an effect in a repository that the person cannot open' => [function (): void {
            Queue::fake();
            askGitHubWhoOpensRepositories();
            Repository::factory()->create(['slug' => 'acme/widgets', 'github_visibility' => 'private']);
            $this->run->update(['repository' => 'acme/widgets']);
            $effect = $this->ledger->record($this->run, AutomationEffectKind::LabelAdded, 'pull_request', 'acme/widgets#7', ['label' => 'yak'], true);

            $this->actingAs($this->owner)->post(route('automations.effects.undo', [$this->automation, $effect]))->assertNotFound();
            Queue::assertNothingPushed();
        }],

        'ties a connection call to its run and records a write in the ledger with the secrets removed' => [function (): void {
            resolveHostsPublicly();
            fakeMcpServer('Done');
            $connection = Connection::factory()->create(['slug' => 'tracker', 'name' => 'Tracker']);
            ConnectionCredential::factory()->create(['connection_id' => $connection->id, 'user_id' => null, 'secret' => ['token' => 'tok']]);
            $thread = Thread::factory()->create(['automation_run_id' => $this->run->id, 'status' => ThreadStatus::Open]);
            $caller = app(ConnectionCaller::class);

            $caller->call($connection, null, 'save_issue', ['title' => 'Fix', 'api_key' => 'sk-secret-value'], $thread->id);
            $caller->call($connection, null, 'plain_call', [], null);

            $effect = AutomationEffect::query()->sole();
            expect(ConnectionCall::query()->where('tool', 'save_issue')->sole()->automation_run_id)->toBe($this->run->id)
                ->and(ConnectionCall::query()->where('tool', 'plain_call')->sole()->automation_run_id)->toBeNull()
                ->and($effect)->kind->toBe(AutomationEffectKind::ConnectionCall)->automation_run_id->toBe($this->run->id)->subject_ref->toBe('tracker.save_issue')->can_undo->toBeFalse()
                ->and($effect->detail['input'])->toContain('[removed]')->not->toContain('sk-secret-value');
        }],
    ], function (): void {
        config(['yak.channels.github.installation_id' => 99]);
        $this->owner = User::factory()->create();
        $this->automation = Automation::factory()->active()->create(['created_by_user_id' => $this->owner->id]);
        $this->run = AutomationRun::factory()->create(['automation_id' => $this->automation->id]);
        $this->ledger = app(AutomationLedger::class);
    });
});
