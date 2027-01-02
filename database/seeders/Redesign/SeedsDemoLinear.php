<?php

namespace Database\Seeders\Redesign;

use App\Channels\Linear\DemoLinearIssueClient;
use App\Enums\RepositoryPermission;
use App\Models\LinearOauthConnection;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadLinearIssue;
use App\Models\User;
use App\Services\Repositories\RepositoryPeople;

/**
 * Linear as connected, with threads that already work on some of the tickets of {@see DemoLinearIssueClient}.
 */
trait SeedsDemoLinear
{
    /** Ticket => the title of the demo thread that works on it. */
    private const array TICKET_THREADS = [
        'ENG-231' => 'Round the totals on the invoice',
        'ENG-240' => 'Add a CSV preview to the importer',
        'ENG-217' => 'Faster search',
        'ENG-236' => 'Paginate the audit log',
    ];

    private function demoLinear(): void
    {
        // With the real client the made-up sign-in would only show that Linear cannot be reached.
        if (! config('yak.channels.linear.demo') || LinearOauthConnection::query()->exists()) {
            return;
        }

        $client = new DemoLinearIssueClient;
        $viewer = $this->demoViewer();
        $this->openRepositoriesTo($viewer);
        LinearOauthConnection::factory()->create(['workspace_id' => 'demo-workspace', 'expires_at' => now()->addYears(5), 'created_by_user_id' => $viewer->id]);

        foreach (self::TICKET_THREADS as $identifier => $title) {
            $ticket = $client->lookup($identifier)->snapshot;
            $thread = Thread::query()->withoutGlobalScopes()->where('title', $title)->first();

            if ($ticket !== null && $thread !== null) {
                ThreadLinearIssue::factory()->create(['thread_id' => $thread->id, 'linear_issue_id' => $ticket->id, 'identifier' => $identifier, 'title' => $ticket->title, 'url' => $ticket->url, 'state_name' => $ticket->stateName, 'state_type' => $ticket->stateType, 'linked_by_user_id' => $viewer->id, 'refreshed_at' => now()]);
            }
        }
    }

    /**
     * Without a GitHub account and a repository the start screen asks for those, and shows no tickets.
     */
    private function openRepositoriesTo(User $viewer): void
    {
        $this->person($viewer->name, (string) $viewer->email);

        foreach (Repository::query()->withoutGlobalScopes()->where('slug', 'like', 'acme-%')->get() as $repository) {
            app(RepositoryPeople::class)->rememberAdder($repository, $viewer->refresh(), RepositoryPermission::Admin);
            $repository->update(['people_read_at' => now()->addYears(5)]);
        }
    }
}
