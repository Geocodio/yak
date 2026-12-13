<?php

namespace Database\Seeders\Redesign;

use App\Enums\AutomationRunReason;
use App\Enums\AutomationRunState;
use App\Enums\ConnectionAccess;
use App\Enums\ThreadSource;
use App\Models\Automation;
use App\Models\AutomationRun;
use App\Models\ClaudeAccount;
use App\Models\Connection;
use App\Models\ConnectionCall;
use App\Models\ConnectionCredential;
use App\Models\Repository;
use App\Models\Thread;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * Connections in every state, and automations with their runs, one of them with a number it found.
 */
trait SeedsDemoSettings
{
    /**
     * @return array<string, Connection>
     */
    private function connections(): array
    {
        $tools = fn (string $name, string $description, bool $isReadOnly = true): array => [['name' => $name, 'description' => $description, 'isReadOnly' => $isReadOnly, 'inputSchema' => ['type' => 'object', 'properties' => ['report' => ['type' => 'string']]]]];
        $made = fn (array $attributes): Connection => Connection::factory()->create(['created_by_user_id' => $this->jane->id, ...$attributes]);

        $analytics = $made(['name' => 'Analytics', 'slug' => 'analytics', 'description' => 'Reads invite and traffic numbers.', 'tools' => $tools('read_report', 'Reads a report.')]);
        $billing = Connection::factory()->sensitive()->create(['name' => 'Billing', 'slug' => 'billing', 'description' => 'Reads invoices and plan changes.', 'access' => ConnectionAccess::Chosen, 'created_by_user_id' => $this->jane->id, 'tools' => $tools('read_invoice', 'Reads an invoice.')]);
        $billing->users()->attach([$this->jane->id, $this->priya->id]);
        $tracker = Connection::factory()->personal()->create(['name' => 'Tracker', 'slug' => 'tracker', 'description' => 'Finds and updates issues.', 'created_by_user_id' => $this->jane->id, 'tools' => [...$tools('search_issues', 'Searches issues.'), ...$tools('comment_on_issue', 'Adds a comment to an issue.', false)]]);
        $deploys = $made(['name' => 'Deploys', 'slug' => 'deploys', 'description' => 'Lists the latest deploys.', 'tools' => $tools('list_deploys', 'Lists deploys.'), 'last_error' => 'The server answered with a page instead of a list of tools.']);
        $calendar = $made(['name' => 'Calendar', 'slug' => 'calendar', 'description' => 'Reads the team calendar.', 'tools' => $tools('list_events', 'Lists events.'), 'is_active' => false]);
        $linear = Connection::factory()->personal()->linear()->create(['name' => 'Linear', 'slug' => 'linear', 'description' => 'Finds and updates issues.', 'created_by_user_id' => $this->jane->id, 'tools' => $tools('search_issues', 'Searches issues.')]);

        ConnectionCredential::factory()->create(['connection_id' => $analytics->id, 'user_id' => null, 'secret' => ['token' => 'example']]);
        ConnectionCredential::factory()->create(['connection_id' => $deploys->id, 'user_id' => null, 'secret' => ['token' => 'example']]);
        ConnectionCredential::factory()->create(['connection_id' => $billing->id, 'user_id' => null, 'secret' => ['token' => 'example']]);

        return ['analytics' => $analytics, 'billing' => $billing, 'tracker' => $tracker, 'deploys' => $deploys, 'calendar' => $calendar, 'linear' => $linear];
    }

    /**
     * @param  array<string, Connection>  $connections
     */
    private function connectionUses(array $connections): void
    {
        $thread = Thread::query()->withoutGlobalScopes()->where('name', self::MARKER_NAME)->first();

        foreach (range(1, 6) as $index) {
            ConnectionCall::factory()->create([
                'connection_id' => $connections['analytics']->id, 'user_id' => $this->jane->id, 'thread_id' => $index % 2 === 0 ? $thread?->id : null, 'call_id' => (string) Str::uuid(), 'tool' => 'read_report',
                'input' => '{"report":"invites"}', 'duration_ms' => 180 + $index * 20, 'created_at' => $this->start->addMinutes($index),
            ]);
        }

        ConnectionCall::factory()->create(['connection_id' => $connections['deploys']->id, 'user_id' => $this->jane->id, 'call_id' => (string) Str::uuid(), 'tool' => 'list_deploys', 'input' => '{}', 'is_error' => true, 'error' => 'The server answered with a page instead of a list of tools.', 'duration_ms' => 940, 'created_at' => $this->start->addMinutes(7)]);
    }

    private function automations(Connection $analytics): void
    {
        $team = ClaudeAccount::query()->whereNull('owner_user_id')->value('id');
        $report = Automation::factory()->active()->time()->create(['name' => 'Weekly invite report', 'prompt' => 'Read the invite numbers and tell me what changed this week.', 'schedule' => ['every' => 'weekday', 'at' => '08:00'], 'tell_user_ids' => [$this->jane->id], 'created_by_user_id' => $this->jane->id, 'repository' => 'acme-app', 'claude_account_id' => $team]);
        $deploy = Automation::factory()->active()->call()->create(['name' => 'Triage a failed deploy', 'prompt' => 'Read the failed deploy and tell the team what broke.', 'tell_user_ids' => [$this->priya->id, $this->sam->id], 'created_by_user_id' => $this->priya->id, 'claude_account_id' => $team]);
        $watch = Automation::factory()->active()->check()->create([
            'name' => 'Watch the error rate', 'prompt' => 'The error rate went up. Find the cause.', 'tell_user_ids' => [$this->sam->id], 'created_by_user_id' => $this->sam->id, 'claude_account_id' => $team,
            'check' => ['connectionId' => $analytics->id, 'tool' => 'read_report', 'arguments' => ['report' => 'errors'], 'path' => 'total', 'everyMinutes' => 60, 'rule' => ['kind' => 'above', 'value' => 100, 'window' => 5]],
            'check_state' => ['lastReading' => 132, 'lastCheckedAt' => $this->start->addMinutes(55)->toIso8601String()],
        ]);
        Automation::factory()->create(['name' => 'Monthly cost summary', 'prompt' => 'Summarise last month cost.', 'schedule' => ['every' => 'month', 'at' => '09:00', 'dayOfMonth' => 1], 'tell_user_ids' => [$this->jane->id], 'created_by_user_id' => $this->jane->id, 'is_draft' => false, 'paused_reason' => 'Billing needs somebody to sign in again.']);

        // Without an account it runs on Priya's own one, so the others see only its name.
        Automation::factory()->active()->time()->create(['name' => 'My review list', 'prompt' => 'List the pull requests that wait for me.', 'created_by_user_id' => $this->priya->id]);

        foreach ([[$report, 'Invites rose by a fifth'], [$deploy, 'The deploy failed on a missing setting'], [$watch, 'Errors rose to 132, above the limit of 100']] as $index => [$automation, $headline]) {
            foreach (range(0, 7) as $run) {
                $startedAt = $this->start->subDays(7 - $run)->addMinutes($index);
                $state = match (true) {
                    $index === 2 => $run === 7 ? AutomationRunState::Result : AutomationRunState::Quiet,
                    $run === 6 && $index === 1 => AutomationRunState::Failed,
                    $run === 5 && $index === 0 => AutomationRunState::Skipped,
                    $run % 3 === 0 => AutomationRunState::Result,
                    default => AutomationRunState::Quiet,
                };
                $thread = $state === AutomationRunState::Result && $run >= 3 ? $this->automationThread($automation, $headline, $startedAt) : null;
                $automationRun = AutomationRun::factory()->create([
                    'automation_id' => $automation->id, 'thread_id' => $thread?->id, 'reason' => $index === 0 ? AutomationRunReason::Time : ($index === 1 ? AutomationRunReason::Call : AutomationRunReason::Check),
                    'started_at' => $startedAt, 'finished_at' => $startedAt->addMinutes(2), 'state' => $state, 'headline' => $state === AutomationRunState::Result ? $headline : null,
                    ...$automation->readingColumns($index === 2 ? [38, 44, 41, 52, 47, 58, 63, 132][$run] : null),
                ]);
                $thread?->forceFill(['automation_run_id' => $automationRun->id])->save();
            }
        }

        AutomationRun::factory()->create(['automation_id' => $report->id, 'reason' => AutomationRunReason::Manual, 'state' => AutomationRunState::Running, 'started_at' => $this->start->addMinutes(58)]);
    }

    private function automationThread(Automation $automation, string $headline, \DateTimeInterface $startedAt): Thread
    {
        $this->setNow(CarbonImmutable::instance($startedAt));
        [$thread, $task] = $this->thread($automation->name, Repository::WORKSPACE_SLUG, ['source' => ThreadSource::Automation, 'last_activity_at' => $startedAt], $automation->prompt, $this->jane);
        $minute = (int) $this->start->diffInMinutes($startedAt, false);
        $this->answered($thread, $task, $minute, $minute + 2, $this->jane);
        $this->say($thread, $this->assistant($headline . '.'));

        return $thread;
    }
}
