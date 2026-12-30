<?php

namespace Database\Seeders\Redesign;

use App\Enums\NoteSurface;
use App\Enums\StopKind;
use App\Enums\TaskStatus;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadKind;
use App\Enums\ThreadSandboxState;
use App\Enums\ThreadSource;
use App\Enums\ThreadStatus;
use App\Enums\TurnState;
use App\Models\Automation;
use App\Models\Connection;
use App\Models\Repository;
use App\Models\ThreadConnectionRequest;
use App\Models\ThreadDecision;
use App\Models\ThreadNote;
use App\Services\Threads\Decisions\ThreadDecisions;
use App\Services\Threads\ThreadComments;
use App\Services\Threads\ThreadParticipants;
use Illuminate\Support\Str;

/**
 * The threads around the main story, one for each thing the lists and cards can show.
 */
trait SeedsDemoThreads
{
    private function otherThreads(): void
    {
        $this->closedThread();
        $this->waitingThread();
        $this->runningThread();
        $this->failedThreads();
        $this->researchThread();
        $this->workspaceThreads();
    }

    private function closedThread(): void
    {
        $this->setClock(5);
        [$closed, $task] = $this->thread('Speed up the invoice export', 'acme-app', ['source' => ThreadSource::Slack, 'status' => ThreadStatus::Closed, 'closed_at' => $this->start->addMinutes(20), 'close_reason' => 'pr_merged', 'last_activity_at' => $this->start->addMinutes(20)], 'The invoice export times out for large accounts. Can you look at it?', $this->jane, ['pr_merged_at' => $this->start->addMinutes(20)]);
        $this->answered($closed, $task, 5, 18, $this->jane);
        $closed->primaryRepository?->forceFill(['pull_request_number' => 212, 'pull_request_state' => 'merged', 'pull_request_url' => 'https://github.com/acme/app/pull/212', 'pull_request_title' => $closed->title, 'ci_status' => 'passing', 'additions' => 64, 'deletions' => 21, 'changed_files' => 3])->save();
        $this->say($closed, $this->assistant('The export now streams rows in chunks, so large accounts no longer time out. The pull request is open for review.'));
    }

    private function waitingThread(): void
    {
        $this->setClock(46);
        [$waiting] = $this->thread('Add a CSV preview to the importer', 'acme-website', [
            'source' => ThreadSource::Linear, 'blocked_reason' => ThreadBlockReason::WaitingForSandbox, 'blocked_at' => $this->start->addMinutes(46), 'last_activity_at' => $this->start->addMinutes(46),
        ], 'Show the first ten rows of a CSV before the import starts.', $this->priya, ['status' => TaskStatus::Pending, 'started_at' => null, 'completed_at' => null, 'pr_url' => null]);
        $waiting->forceFill(['queued_for_slot_at' => $this->start->addMinutes(46)])->save();
    }

    private function runningThread(): void
    {
        $this->setClock(40);
        [$running, $task] = $this->thread('Update the importer docs', 'acme-docs', ['source' => ThreadSource::Dashboard, 'last_activity_at' => $this->start->addMinutes(40), 'sandbox_state' => ThreadSandboxState::Running, 'sandbox_container' => 'demo-running'], 'Update the importer docs for the new column mapping.', $this->sam);
        $this->prompt($running, $this->run_($running, $task, 40, null, TurnState::Running), (string) $task->description, $this->sam);
        $this->work($running, 6);
    }

    /**
     * Two threads of one title that failed the same way stand for one row in the sidebar.
     */
    private function failedThreads(): void
    {
        foreach ([32, 41] as $minute) {
            $this->setClock($minute);
            [$thread, $task] = $this->thread('Fix the failing nightly import', 'acme-app', ['source' => ThreadSource::Sentry, 'last_activity_at' => $this->start->addMinutes($minute + 4)], 'The nightly import failed with a timeout.', $this->jane, ['status' => TaskStatus::Failed, 'error_log' => 'The sandbox ran out of memory while it read the file.', 'stop_kind' => StopKind::YakStopped, 'stop_summary' => 'The sandbox ran out of memory while it read the file.']);
            $this->answered($thread, $task, $minute, $minute + 4, $this->jane, TurnState::Failed);
            $this->say($thread, $this->assistant('The import reads the whole file at once. I will run it with the largest file to see where the time goes.'));
            $this->work($thread, 6);
        }
    }

    private function researchThread(): void
    {
        $this->setClock(14);
        [$research, $task] = $this->thread('Why did the nightly import stop?', 'acme-app', ['source' => ThreadSource::Sentry, 'kind' => ThreadKind::Research, 'last_activity_at' => $this->start->addMinutes(14)], 'The nightly import stopped on Monday. Find out why.', $this->jane);
        $this->answered($research, $task, 12, 14, $this->jane);
        $this->say($research, $this->assistant($this->longReport()));
        $research->forceFill(['open_questions' => [['id' => (string) Str::uuid(), 'userId' => $this->jane->id, 'runId' => null, 'questions' => [['text' => 'Do you want me to open a pull request for that?', 'options' => ['Yes, open one', 'No, leave it']]]]]])->save();
    }

    private function workspaceThreads(): void
    {
        $this->setClock(16);
        [$notes, $notesTask] = $this->thread('Draft the announcement for team invites', Repository::WORKSPACE_SLUG, ['source' => ThreadSource::Dashboard, 'last_activity_at' => $this->start->addMinutes(16)], 'Draft a short announcement for the new team invites.', $this->jane);
        $this->answered($notes, $notesTask, 16, 17, $this->jane);
        $this->say($notes, $this->assistant('Here is a first version of the announcement. Tell me which tone you want.'));
        $page = $this->sharedPage($notesTask, 'announcement.html', 'Work together in one team', '<p>From today you can invite the whole team. Everybody sees the same data, and you decide who may change it.</p><h2>What is new</h2><ul><li>Invite people by email</li><li>See who has not answered yet</li><li>Take an invite back at any time</li></ul>');
        ThreadNote::factory()->done()->create([
            'thread_id' => $notes->id, 'author_user_id' => $this->jane->id, 'author_name' => $this->jane->name, 'number' => 1, 'surface' => NoteSurface::SharedFile, 'body' => 'Say who may change the data.', 'outcome_summary' => 'Added it to the first paragraph.',
            'anchor' => ['artifactId' => (string) $page->public_id, 'fileName' => 'announcement.html', 'version' => 1, 'yakId' => null, 'selector' => 'p', 'tag' => 'p', 'text' => 'From today you can invite the whole team.', 'elementPath' => 'html > body > p', 'claudeYakId' => null],
        ]);
        $notes->forceFill(['last_note_number' => 1])->save();

        $this->setClock(48);
        [$numbers, $numbersTask] = $this->thread('Check how many invites were sent this week', Repository::WORKSPACE_SLUG, ['source' => ThreadSource::Dashboard, 'last_activity_at' => $this->start->addMinutes(48)], 'Look up how many invites teams sent this week.', $this->jane);
        $this->answered($numbers, $numbersTask, 48, 50, $this->jane);
        $this->say($numbers, $this->assistant('I need two connections for this. Sign in to Tracker, and allow Billing for this thread.'));
        ThreadConnectionRequest::factory()->create(['thread_id' => $numbers->id, 'connection_id' => Connection::query()->where('slug', 'tracker')->value('id'), 'user_id' => $this->jane->id, 'kind' => 'sign_in']);
        ThreadConnectionRequest::factory()->create(['thread_id' => $numbers->id, 'connection_id' => Connection::query()->where('slug', 'billing')->value('id'), 'user_id' => $this->jane->id, 'kind' => 'sensitive']);

        $this->setClock(52);
        [$watch, $watchTask] = $this->thread('Tell me when invites look wrong', Repository::WORKSPACE_SLUG, ['source' => ThreadSource::Dashboard, 'last_activity_at' => $this->start->addMinutes(52)], 'Tell me when the number of failed invites goes up.', $this->jane);
        $this->answered($watch, $watchTask, 52, 54, $this->jane);
        $this->say($watch, $this->assistant('I wrote an automation that checks the failed invites every hour. Turn it on when it looks right.'));
        Automation::factory()->check()->create([
            'name' => 'Watch failed invites', 'prompt' => 'The number of failed invites went up. Find out why.', 'thread_id' => $watch->id, 'tell_user_ids' => [$this->jane->id], 'created_by_user_id' => $this->jane->id,
            'check' => ['connectionId' => Connection::query()->where('slug', 'analytics')->value('id'), 'tool' => 'read_report', 'arguments' => ['report' => 'failed_invites'], 'path' => 'total', 'everyMinutes' => 60, 'rule' => ['kind' => 'above', 'value' => 20, 'window' => 3]],
        ]);
    }

    /**
     * A thread two people work in at once, with their notes, a comment and a decision between their requests.
     */
    private function sharedWork(): void
    {
        $this->setClock(20);
        [$thread, $task] = $this->thread('Redesign the billing settings page', 'acme-app', ['source' => ThreadSource::Dashboard, 'shared_work_started_at' => $this->start->addMinutes(20), 'last_activity_at' => $this->start->addMinutes(22)], 'Group the billing settings into sections.', $this->priya);
        $run = $this->run_($thread, $task, 20, 22, TurnState::Completed);
        $this->prompt($thread, $run, $task->description, $this->priya);
        $this->say($thread, $this->assistant('I grouped the settings into Plan, Payment and Invoices.'));

        foreach ([$this->priya, $this->sam] as $user) {
            app(ThreadParticipants::class)->record($thread, $user, now());
        }

        $this->setClock(23);
        app(ThreadComments::class)->add($thread, $this->sam, 'Can we keep Invoices at the bottom?');
        ThreadNote::factory()->sent()->create(['thread_id' => $thread->id, 'author_user_id' => $this->priya->id, 'author_name' => $this->priya->name, 'number' => 1, 'body' => 'Use the shared formatDate helper here.', 'anchor' => ['repo' => 'acme-app', 'path' => 'resources/js/billing/Invoices.tsx', 'side' => 'new', 'startLine' => 22, 'endLine' => 22, 'linesHash' => sha1('const total = items.length;'), 'lines' => ['const total = items.length;']]]);
        ThreadNote::factory()->create(['thread_id' => $thread->id, 'author_user_id' => $this->sam->id, 'author_name' => $this->sam->name, 'number' => 2, 'body' => 'This label should say Payment method.']);
        $decision = ThreadDecision::factory()->create(['thread_id' => $thread->id, 'first_user_id' => $this->priya->id, 'first_name' => $this->priya->name, 'first_text' => 'Group the settings by plan, payment and invoices.', 'second_user_id' => $this->sam->id, 'second_name' => $this->sam->name, 'second_text' => 'Keep one long list with a search box.', 'reason' => 'Both change how the page is laid out.', 'task_run_id' => $run->id]);
        $decisions = app(ThreadDecisions::class);
        $decisions->record($thread, $decision);
        $decisions->publish();
        $thread->forceFill(['last_note_number' => 2])->save();
    }

    private function longReport(): string
    {
        $sections = ['The import stopped because the nightly job ran out of memory on the largest file.', 'The file grew from 40 MB to 310 MB after the new partner feed went live.', 'The job loads every row before it writes the first one.'];

        return "## What happened\n\n" . implode("\n\n", $sections) . "\n\n## Evidence\n\n" . implode("\n", array_map(fn (int $index): string => "- Run {$index} read {$index}00 MB and stopped at row " . $index * 41000 . '.', range(1, 6))) . "\n\n## What I would change\n\nRead the file in chunks of 5,000 rows and write each chunk before the next one. This keeps memory flat, and it needs one change in the importer and one test.";
    }
}
