<?php

use App\Enums\RepositoryPermission;
use App\Enums\TurnMessageState;
use App\Enums\TurnState;
use App\Models\Artifact;
use App\Models\ClaudeAccount;
use App\Models\LinearOauthConnection;
use App\Models\Project;
use App\Models\ProjectDecision;
use App\Models\ProjectFile;
use App\Models\ProjectFileUse;
use App\Models\ProjectMove;
use App\Models\ProjectPin;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadLinearIssue;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Projects\ProjectMoves;
use App\Services\Remote\RemoteRead;
use App\Services\Threads\ThreadEventPublisher;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Support\SavedPage;

/*
 * The pages of projects in the states the server builds, saved for the page tests in tests/Pages/projects.
 * UPDATE_PAGE_FIXTURES=1 saves them again.
 */
beforeEach(function (): void {
    SavedPage::start();
    Storage::fake('artifacts');
    $this->jane = User::factory()->create(['name' => 'Jane Cooper', 'email' => 'jane@example.com']);
    $this->priya = User::factory()->create(['name' => 'Priya Shah', 'email' => 'priya@example.com']);
    ClaudeAccount::factory()->create(['owner_user_id' => $this->jane->id, 'is_default' => true]);
    $this->web = Repository::factory()->create(['slug' => 'acme/web', 'name' => 'web', 'is_active' => true, 'is_default' => true]);
    $this->actingAs($this->jane);
});

function savedProject(string $id, string $name, array $attributes = []): Project
{
    return tap(Project::factory()->create(['name' => $name, ...$attributes]), fn (Project $project) => $project->forceFill(['public_id' => $id])->save());
}

function savedProjectThread(string $id, string $title, ?Project $project, User $owner, array $attributes = []): Thread
{
    return Thread::factory()->create(['public_id' => $id, 'title' => $title, 'repo' => 'acme/web', 'project_id' => $project?->id, 'created_by_user_id' => $owner->id, 'owner_user_id' => $owner->id, 'last_activity_at' => now(), ...$attributes]);
}

function savedProjectFile(string $id, string $name, Project $project, ?Thread $thread, string $content): ProjectFile
{
    return tap(ProjectFile::factory()->containing($content)->create(['project_id' => $project->id, 'name' => $name, 'thread_id' => $thread?->id]), fn (ProjectFile $file) => $file->forceFill(['public_id' => $id])->save());
}

it('saves a project with threads in every group, files, instructions and decisions, and a thread in it', function (): void {
    askGitHubWhoOpensRepositories();
    letOpen($this->web, RepositoryPermission::Write, $this->jane);
    letOpen(Repository::factory()->create(['slug' => 'acme/billing', 'github_visibility' => 'private']), RepositoryPermission::Write, $this->priya);
    LinearOauthConnection::factory()->create();
    Http::fake(['api.linear.app/graphql' => Http::response(['data' => []])]);
    $project = savedProject('prjct001', 'Checkout redesign', [
        'instructions' => "Keep the old checkout until all of this is live.\nThe goal is one page, in under a minute.",
        'instructions_by_user_id' => $this->priya->id,
        'instructions_changed_at' => '2026-02-27 09:00:00',
    ]);

    $asks = savedProjectThread('thread01', 'Pay with a saved card', null, $this->jane, ['open_questions' => [['id' => 'q1', 'userId' => $this->jane->id, 'runId' => null, 'questions' => [['text' => 'Should a saved card ask for the security code again?', 'options' => ['Always', 'Only for large orders', 'Never']]]]]]);
    YakTask::factory()->success()->create(['thread_id' => $asks->id, 'started_by_user_id' => $this->jane->id, 'pr_url' => null]);
    app(ProjectMoves::class)->move($asks, $project, $this->jane);
    $turn = savedProjectThread('thread02', 'Shorten the address step', $project, $this->jane, ['created_at' => '2026-02-26 09:00:00', 'last_activity_at' => '2026-02-27 09:00:00']);
    YakTask::factory()->success()->create(['thread_id' => $turn->id, 'started_by_user_id' => $this->jane->id, 'pr_url' => null]);
    $works = savedProjectThread('thread03', 'Show the total on every step', $project, $this->priya, ['created_at' => '2026-02-25 09:00:00']);
    TaskRun::factory()->create(['thread_id' => $works->id, 'yak_task_id' => YakTask::factory()->create(['thread_id' => $works->id])->id, 'turn_state' => TurnState::Running]);
    savedProjectThread('thread04', 'Look at where people stop', $project, $this->jane, ['status' => 'closed', 'closed_at' => '2026-02-20 09:00:00', 'created_at' => '2026-02-18 09:00:00']);
    savedProjectThread('thread05', 'Charge the card twice at most', $project, $this->priya, ['repo' => 'acme/billing', 'created_at' => '2026-02-17 09:00:00']);

    $sketch = savedProjectFile('pfxle001', 'checkout-sketch.html', $project, $turn, '<h1 style="font:600 90px sans-serif">Checkout</h1>');
    savedProjectFile('pfxle002', 'where-people-stop.csv', $project, null, "step,people\npay,12\n");
    $notes = savedProjectFile('pfxle003', 'notes.md', $project, $asks, '# Notes');
    savedProjectFile('pfxle004', 'charges.md', $project, null, 'private')->update(['repositories' => ['acme/billing']]);

    foreach ([['pdecs001', 'A person can always check out without an account.', $asks, '2026-02-27 09:00:00'], ['pdecs002', 'The button says "Pay now", not "Submit".', null, '2026-02-28 09:00:00']] as [$id, $text, $thread, $at]) {
        ProjectDecision::factory()->create(['project_id' => $project->id, 'user_id' => $this->priya->id, 'thread_id' => $thread?->id, 'text' => $text, 'created_at' => $at])->forceFill(['public_id' => $id])->save();
    }

    SavedPage::matches('projects/full', $this->get(route('projects.show', $project)));

    // The thread reads the sketch, which changed since, and gave its notes.
    $sketch->versions()->create(['version' => 2, 'path' => $sketch->versions()->sole()->path, 'hash' => 'b', 'bytes' => 9, 'thread_id' => $turn->id, 'repositories' => []]);
    $sketch->update(['current_version' => 2]);
    ProjectFileUse::query()->create(['project_file_id' => $sketch->id, 'thread_id' => $asks->id, 'delivered_version' => 1, 'read_version' => 1]);
    $artifact = Artifact::factory()->shared('notes.md')->create(['yak_task_id' => $asks->tasks()->withoutGlobalScopes()->sole()->id]);
    $artifact->forceFill(['public_id' => '01JNB0000000000000000NOTES'])->save();
    ProjectFileUse::query()->create(['project_file_id' => $notes->id, 'thread_id' => $asks->id, 'artifact_id' => $artifact->id, 'given_version' => 1]);
    $asks->update(['open_questions' => null]);
    $run = TaskRun::factory()->create(['yak_task_id' => $asks->tasks()->withoutGlobalScopes()->sole()->id, 'thread_id' => $asks->id, 'turn_state' => TurnState::Completed]);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'state' => TurnMessageState::Started, 'text' => 'A guest never sees a saved card.', 'author_user_id' => $this->jane->id]);
    app(ThreadEventPublisher::class)->append($asks->id, 'entry', ['role' => 'assistant', 'messageId' => 'm1', 'blocks' => [['type' => 'text', 'text' => 'The card shows only to people who sign in.']]]);
    ProjectMove::query()->sole()->forceFill(['public_id' => 'pmove001'])->save();

    SavedPage::thread('projects/thread', $asks->refresh());
});

it('saves a project without anything in it, with the threads that could come in', function (): void {
    savedProjectThread('thread11', 'Fix one bad row that stops the whole run', null, $this->jane);
    savedProjectThread('thread12', 'Let people sign in with a passkey', null, $this->jane, ['visibility' => 'private']);

    SavedPage::matches('projects/empty', $this->get(route('projects.show', savedProject('prjct002', 'Loyalty points'))));
});

it('saves all projects, with those only in Linear', function (): void {
    $connection = LinearOauthConnection::factory()->create();
    RemoteRead::put("linear-projects:{$connection->id}", array_map(fn (int $number): array => ['id' => "lin-{$number}", 'name' => "Idea {$number} from Linear", 'url' => null, 'statusType' => 'started'], range(1, 6)));
    $billing = savedProject('prjct011', 'Usage billing', ['linear_project_id' => 'lin-1', 'linear_name' => 'Usage billing', 'linear_number' => 'P-ENG-15']);
    $thread = savedProjectThread('thread21', 'Show usage warnings', $billing, $this->jane, ['open_questions' => [['id' => 'q1', 'userId' => $this->jane->id, 'runId' => null, 'questions' => [['text' => 'Which limit?', 'options' => []]]]]]);
    ThreadLinearIssue::factory()->create(['thread_id' => $thread->id, 'identifier' => 'ENG-214', 'linear_project_id' => 'lin-1']);
    ProjectPin::query()->create(['user_id' => $this->jane->id, 'project_id' => savedProject('prjct012', 'Help center')->id]);
    savedProject('prjct013', 'Mobile app');
    savedProject('prjct014', 'Old checkout', ['closed_at' => '2026-02-01 09:00:00', 'close_reason' => 'person']);

    SavedPage::matches('projects/all', $this->get(route('projects.index')), ['/projects/list' => route('projects.list')]);
});

it('saves the page before the first project', function (): void {
    SavedPage::matches('projects/none', $this->get(route('projects.index')));
});
