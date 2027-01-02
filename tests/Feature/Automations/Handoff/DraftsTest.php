<?php

use App\Enums\AutomationDraftState;
use App\Enums\AutomationEffectKind;
use App\Enums\GitHubVisibility;
use App\Enums\StartMode;
use App\Enums\ThreadStatus;
use App\Models\Automation;
use App\Models\AutomationDraft;
use App\Models\AutomationMemoryVersion;
use App\Models\AutomationRun;
use App\Models\ClaudeAccount;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Automations\AutomationHandOff;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;

beforeEach(function (): void {
    $this->setUpScenario = function (): void {
        Queue::fake();
        Mail::fake();
        $this->person = User::factory()->create();
        Repository::factory()->create(['slug' => 'acme/app']);
        $this->automation = Automation::factory()->active()->time()->create([
            'created_by_user_id' => $this->person->id, 'repository' => 'acme/app', 'claude_account_id' => ClaudeAccount::factory()->system()->create()->id, 'start_mode' => StartMode::Draft,
        ]);
        $this->run = AutomationRun::factory()->create(['automation_id' => $this->automation->id, 'repository' => 'acme/app', 'acts_for_user_id' => $this->person->id, 'thread_id' => Thread::factory()->create(['repo' => 'acme/app'])->id]);
        $this->draft = handoffAreaDraft($this->run, ['key' => 'flaky-1', 'title' => 'Fix the flaky test']);
    };
    ($this->setUpScenario)();

    // Each scenario of a test starts from the same empty state, without the cost of another app start.
    $this->nextScenario = function (): void {
        DB::rollBack();
        DB::beginTransaction();
        Cache::flush();
        auth()->forgetGuards();
        session()->flush();
        freezeTestClock();
        ($this->setUpScenario)();
    };
});

function handoffAreaDraft(AutomationRun $run, array $attributes = []): AutomationDraft
{
    return AutomationDraft::factory()->create(['automation_id' => $run->automation_id, 'automation_run_id' => $run->id, 'payload' => ['what' => 'Make it stable.', 'repo' => 'acme/app'], ...$attributes]);
}

function handoffAreaPost(string $action, AutomationDraft $draft, array $data = [], ?User $by = null): mixed
{
    return test()->actingAs($by ?? test()->person)->post(route("automations.drafts.{$action}", [test()->automation, $draft]), $data);
}

function handoffAreaMemory(Automation $automation): ?AutomationMemoryVersion
{
    return AutomationMemoryVersion::query()->where('automation_id', $automation->id)->orderByDesc('number')->first();
}

it('starts a draft once, and keeps it waiting when it expired or nobody is left', function (): void {
    (function (): void {
        handoffAreaPost('start', $this->draft)->assertRedirect()->assertSessionHas('success', 'Thread started.');

        $thread = Thread::query()->where('automation_key', 'flaky-1')->sole();
        expect($this->draft->fresh())->state->toBe(AutomationDraftState::Started)->thread_id->toBe($thread->id)->decided_by_user_id->toBe($this->person->id)
            ->and($thread)->started_by_run_id->toBe($this->run->id)->owner_user_id->toBe($this->person->id)->title->toBe('Fix the flaky test')
            ->and(YakTask::query()->where('thread_id', $thread->id)->sole()->description)->toContain('Make it stable.')
            ->and($this->run->effects()->sole()->kind)->toBe(AutomationEffectKind::ThreadStarted)
            ->and($this->automation->fresh()->last_attended_at)->not->toBeNull();

        handoffAreaPost('start', $this->draft)->assertSessionHasErrors(['draft' => 'This draft was started, skipped or expired already.']);
        handoffAreaPost('skip', $this->draft)->assertSessionHasErrors('draft');

        expect(Thread::query()->where('automation_key', 'flaky-1')->count())->toBe(1);
    })->call($this);

    ($this->nextScenario)();
    (function (): void {
        $late = handoffAreaDraft($this->run, ['expires_at' => now()]);

        handoffAreaPost('start', $late)->assertSessionHasErrors('draft');

        expect($late->fresh()->state)->toBe(AutomationDraftState::Waiting);
    })->call($this);

    ($this->nextScenario)();
    (function (): void {
        $this->person->delete();

        handoffAreaPost('start', $this->draft, by: User::factory()->admin()->create())->assertSessionHasErrors(['draft' => 'Nobody is left that this automation acts for. An admin can adopt it first.']);

        expect($this->draft->fresh())->state->toBe(AutomationDraftState::Waiting)->decided_by_user_id->toBeNull()->decided_at->toBeNull();
    })->call($this);
});

it('checks the card and its limits again when a person starts a draft', function (): void {
    foreach ([
        'the repository left the list' => [fn ($test) => $test->automation->update(['repository_mode' => 'list', 'repositories' => ['acme/other']]), 'acme/app is no longer one of the repositories of this automation.'],
        'the repository is off' => [fn () => Repository::query()->update(['is_active' => false]), 'acme/app is not an active repository any more.'],
        'the repository turned public' => [function ($test): void {
            Repository::factory()->create(['slug' => 'acme/api', 'github_visibility' => GitHubVisibility::Public]);
            $test->automation->update(['repository_mode' => 'list', 'repositories' => ['acme/app', 'acme/api']]);
            $test->draft->update(['payload' => ['what' => 'x', 'repo' => 'acme/api']]);
        }, 'acme/api is public now'],
        'it may not start threads any more' => [fn ($test) => $test->automation->update(['start_mode' => StartMode::Never]), 'may not start threads any more'],
        'too many open' => [function ($test): void {
            $test->automation->update(['guardrails' => ['open_at_once' => 1]]);
            Thread::factory()->create(['started_by_run_id' => $test->run->id, 'status' => ThreadStatus::Open]);
        }, '1 may be open at once'],
        'too many open in the repository' => [function ($test): void {
            $test->automation->update(['guardrails' => ['repositories' => ['acme/app' => ['open_at_once' => 1]]]]);
            Thread::factory()->create(['started_by_run_id' => $test->run->id, 'status' => ThreadStatus::Open, 'repo' => 'acme/app']);
        }, '1 may be open there at once'],
        'the budget is used' => [fn () => Repository::query()->update(['automation_pr_budget' => 0]), 'used the pull request budget of acme/app'],
    ] as $row) {
        ($this->nextScenario)();
        (function (Closure $change, string $message): void {
            $change($this);

            handoffAreaPost('start', $this->draft)->assertSessionHasErrors('draft');

            expect(session('errors')->first('draft'))->toContain($message)
                ->and($this->draft->fresh())->state->toBe(AutomationDraftState::Waiting)->decided_at->toBeNull()
                ->and(Thread::query()->where('automation_key', 'flaky-1')->exists())->toBeFalse();
        })->call($this, ...array_values(is_array($row) ? $row : [$row]));
    }
});

it('starts one of two drafts when the second Start comes while the first thread is being created', function (): void {
    $this->automation->update(['guardrails' => ['open_at_once' => 1]]);
    $second = handoffAreaDraft($this->run, ['key' => 'flaky-2']);
    $refusal = null;
    Thread::creating(function () use ($second, &$refusal): void {
        if ($refusal !== null) {
            return;
        }

        $refusal = '';

        try {
            app(AutomationHandOff::class)->startDraft($second, $this->person);
        } catch (ValidationException $exception) {
            $refusal = $exception->getMessage();
        }
    });

    handoffAreaPost('start', $this->draft)->assertSessionHas('success', 'Thread started.');

    expect(Thread::query()->where('started_by_run_id', $this->run->id)->pluck('automation_key')->all())->toBe(['flaky-1'])
        ->and($refusal)->toBe('Another automation thread is starting. Try again in a moment.')
        ->and($second->fresh())->state->toBe(AutomationDraftState::Waiting)->decided_by_user_id->toBeNull()->decided_at->toBeNull();

    handoffAreaPost('start', $second)->assertSessionHasErrors('draft');
    expect(session('errors')->first('draft'))->toContain('1 may be open at once');
});

it('writes a skipped or expired draft into memory without private details or cutting notes', function (): void {
    (function (): void {
        AutomationMemoryVersion::factory()->content('Tests are flaky on Mondays.')->create(['automation_id' => $this->automation->id, 'repository' => 'acme/app', 'number' => 3]);
        $this->draft->update(['title' => "Fix the\n flaky   test"]);

        handoffAreaPost('skip', $this->draft, ['reason' => " Already\nknown "])->assertRedirect()->assertSessionHas('success', 'Draft skipped.');

        $content = "Tests are flaky on Mondays.\n- A person saw the draft \"Fix the flaky test\" (flaky-1) and it was skipped. Reason: Already known";
        expect($this->draft->fresh())->state->toBe(AutomationDraftState::Skipped)->skip_reason->toBe("Already\nknown")->decided_by_user_id->toBe($this->person->id)
            ->and(handoffAreaMemory($this->automation))->number->toBe(4)->content->toBe($content)->sha256->toBe(hash('sha256', $content))
            ->repository->toBe('acme/app')->created_by_user_id->toBe($this->person->id)->note->toBe('A draft was decided');
    })->call($this);

    ($this->nextScenario)();
    (function (): void {
        $this->draft->update(['title' => str_repeat('t', 101), 'key' => null]);

        handoffAreaPost('skip', $this->draft, ['reason' => '  '])->assertRedirect();

        expect($this->draft->fresh()->skip_reason)->toBeNull()
            ->and(handoffAreaMemory($this->automation))->number->toBe(1)->content->toBe('- A person saw the draft "' . str_repeat('t', 100) . '..." and it was skipped');
    })->call($this);

    ($this->nextScenario)();
    (function (): void {
        AutomationMemoryVersion::factory()->content(str_repeat('x', 7990))->create(['automation_id' => $this->automation->id, 'repository' => 'acme/app']);

        handoffAreaPost('skip', $this->draft)->assertRedirect();

        expect(handoffAreaMemory($this->automation)->number)->toBe(1)->and($this->draft->fresh()->state)->toBe(AutomationDraftState::Skipped);
    })->call($this);

    foreach (['private' => false, 'gone' => true] as $row) {
        ($this->nextScenario)();
        (function (bool $isGone): void {
            $this->run->update(['thread_id' => $isGone ? null : Thread::factory()->private($this->person)->create(['repo' => 'acme/app'])->id]);

            handoffAreaPost('skip', $this->draft, ['reason' => 'Customer asked'])->assertRedirect();

            expect(handoffAreaMemory($this->automation)->content)->toBe('- A person saw a draft from a private thread and it was skipped');
        })->call($this, ...array_values(is_array($row) ? $row : [$row]));
    }

    ($this->nextScenario)();
    (function (): void {
        $old = handoffAreaDraft($this->run, ['title' => 'Old one', 'key' => 'old', 'expires_at' => now()]);

        $this->artisan('automations:expire-drafts')->expectsOutput('Expired 1 drafts.')->assertSuccessful();

        expect($old->fresh())->state->toBe(AutomationDraftState::Expired)->decided_at->not->toBeNull()
            ->and($this->draft->fresh()->state)->toBe(AutomationDraftState::Waiting)
            ->and(handoffAreaMemory($this->automation)->content)->toBe('- A person saw the draft "Old one" (old) and it expired after 7 days without an answer');
    })->call($this);
});

it('leaves drafts of other automations, long reasons and people who may not change it alone', function (): void {
    (function (): void {
        handoffAreaPost('skip', AutomationDraft::factory()->create())->assertNotFound();
        handoffAreaPost('start', AutomationDraft::factory()->create())->assertNotFound();
        handoffAreaPost('skip', $this->draft, by: User::factory()->create())->assertForbidden();
        handoffAreaPost('skip', $this->draft, ['reason' => str_repeat('x', 501)])->assertSessionHasErrors('reason');

        expect($this->draft->fresh()->state)->toBe(AutomationDraftState::Waiting);
    })->call($this);
});
