<?php

namespace App\Console\Commands;

use App\Enums\JointTestState;
use App\Enums\ThreadStatus;
use App\Models\ThreadPlan;
use App\Services\Stacks\PublicTextChecks;
use App\Services\Stacks\StackProgress;
use App\Services\Stacks\StackResultBatcher;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

#[Signature('yak:deliver-stack-results')]
#[Description('Deliver queued sub-thread results to their parents once every child is done or the wait window passed, and move waiting joint tests on')]
class DeliverStackResultsCommand extends Command
{
    public function handle(StackResultBatcher $batcher, StackProgress $progress): int
    {
        $delivered = $batcher->deliverDue(CarbonImmutable::now());

        $this->info("Delivered results to {$delivered} thread(s).");

        // A text that a person sent and that did not arrive is delivered here.
        app(PublicTextChecks::class)->deliverPending();
        app(PublicTextChecks::class)->startIdleQueues();

        // A cleared block, a withdrawn message or a lost worker sends no event, so a test that is not done is asked again here.
        ThreadPlan::query()->where('needs_joint_test', true)->whereNotNull('started_at')
            ->where(fn (Builder $query) => $query->whereNull('joint_test_state')->orWhereIn('joint_test_state', [JointTestState::Waiting, JointTestState::Running]))
            ->whereHas('thread', fn (Builder $query) => $query->where('status', ThreadStatus::Open))
            ->pluck('thread_id')
            ->each(fn (int $threadId) => $progress->check($threadId));

        return self::SUCCESS;
    }
}
