<?php

use App\Enums\StartMode;
use App\Enums\ThreadStatus;
use App\Models\Automation;
use App\Models\AutomationDraft;
use App\Models\AutomationRun;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Services\Automations\Prompt\HandOffSection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    $this->setUpScenario = function (): void {
        $this->repository = Repository::factory()->create(['slug' => 'acme/app']);
        $this->automation = Automation::factory()->active()->time()->create(['repository' => 'acme/app', 'start_mode' => StartMode::ByItself]);
        $this->run = AutomationRun::factory()->create(['automation_id' => $this->automation->id, 'repository' => 'acme/app']);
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

function handoffAreaSection(AutomationRun $run): string
{
    return app(HandOffSection::class)->render($run->fresh());
}

function handoffAreaEarlier(AutomationRun $run, string $key, array $attributes = []): Thread
{
    return Thread::factory()->create(['started_by_run_id' => $run->id, 'automation_key' => $key, ...$attributes]);
}

it('prints the limits as they stand, what the card allows and the threads of earlier runs', function (): void {
    (function (): void {
        $text = handoffAreaSection($this->run);

        expect($text)->toStartWith("## Starting threads\n")
            ->toContain('Your threads start at once')
            ->toContain('- Threads in this run: at most 3. This run started 0.')
            ->toContain('open at once: at most 5. 0 are open now. Drafts do not count.')
            ->toContain('Pull requests of all automations in acme/app: at most 5, 0 open or on the way now.')
            ->toContain('in the last 30 days, is refused')
            ->toContain('`repo` defaults to acme/app.')
            ->not->toContain('Threads earlier runs started')
            ->not->toContain('public repository');
    })->call($this);

    ($this->nextScenario)();
    (function (): void {
        handoffAreaEarlier($this->run, 'open-one');
        $done = handoffAreaEarlier($this->run, 'done-one', ['status' => ThreadStatus::Closed, 'closed_at' => now()->subDays(29)]);
        ThreadRepository::factory()->withPullRequest(4, 'merged')->create(['thread_id' => $done->id]);
        handoffAreaEarlier($this->run, 'old-one', ['status' => ThreadStatus::Closed, 'closed_at' => now()->subDays(31)]);
        AutomationDraft::factory()->create(['automation_id' => $this->automation->id, 'automation_run_id' => $this->run->id]);

        expect(handoffAreaSection($this->run))->toContain('This run started 4.')
            ->toContain('1 are open now')
            ->toContain('### Threads earlier runs started')
            ->toContain('- key open-one, open, no pull request')
            ->toContain('- key done-one, closed, pull request merged: https://github.com/acme/widgets/pull/4')
            ->not->toContain('old-one');
    })->call($this);

    ($this->nextScenario)();
    (function (): void {
        foreach (range(1, 26) as $number) {
            handoffAreaEarlier($this->run, "key-{$number}.");
        }

        expect(handoffAreaSection($this->run))->toContain('key key-26.')->toContain('key key-2.,')->not->toContain('key key-1.,');
    })->call($this);

    ($this->nextScenario)();
    (function (): void {
        $this->repository->update(['automation_pr_budget' => 0]);
        $thread = Thread::factory()->create();
        $thread->forceFill(['has_public_repo_limits' => true])->saveQuietly();
        $this->run->update(['thread_id' => $thread->id]);
        $this->automation->update(['start_mode' => StartMode::Draft]);

        expect(handoffAreaSection($this->run))->toContain('Your threads wait as drafts until a person starts them.')
            ->toContain('Automations may not open pull requests in acme/app: use kind research there.')
            ->toContain('This is a public repository: you may start threads only in it.');

        $this->automation->update(['start_mode' => StartMode::Never]);

        expect(handoffAreaSection($this->run))->toContain('may not start threads')->not->toContain('start_thread {');
    })->call($this);
});
