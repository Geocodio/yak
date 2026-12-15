<?php

namespace App\Console\Commands;

use App\DataTransferObjects\LinearIssueSnapshot;
use App\Enums\ThreadStatus;
use App\Models\Thread;
use App\Models\YakTask;
use App\Services\Linear\ThreadLinearIssues;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('yak:backfill-thread-linear-issues')]
#[Description('Link the Linear ticket that started each open Linear thread')]
class BackfillThreadLinearIssues extends Command
{
    public function handle(ThreadLinearIssues $links): int
    {
        $count = 0;

        Thread::query()
            ->withoutGlobalScopes()
            ->where('status', ThreadStatus::Open)
            ->whereHas('tasks', fn ($tasks) => $tasks->withoutGlobalScopes()->where('source', 'linear'))
            ->each(function (Thread $thread) use ($links, &$count): void {
                $task = $thread->tasks()->withoutGlobalScopes()->where('source', 'linear')->orderBy('id')->first();
                $context = json_decode((string) $task?->context, true);

                if (! is_array($context) || empty($context['linear_issue_id'])) {
                    return;
                }

                $links->link($thread, new LinearIssueSnapshot(
                    id: (string) $context['linear_issue_id'],
                    identifier: (string) ($context['linear_issue_identifier'] ?? ''),
                    title: (string) ($context['title'] ?? ''),
                    url: (string) ($context['linear_issue_url'] ?? ''),
                ), 'started_thread', null, $this->headSessionId($thread));
                $count++;
            });

        $this->components->info("Linked {$count} Linear tickets.");

        return self::SUCCESS;
    }

    private function headSessionId(Thread $thread): ?string
    {
        $head = $thread->tasks()->withoutGlobalScopes()->where('source', 'linear')->latest('id')->first();

        return $head instanceof YakTask ? ($head->linear_agent_session_id ?: null) : null;
    }
}
