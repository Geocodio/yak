<?php

use App\Ai\Agents\TaskIntentClassifier;
use App\Ai\Agents\YakRequestIntent;
use App\Channels\GitHub\GitHubIssue;
use App\DataTransferObjects\ClarificationQuestion;
use App\Enums\HeldEventKind;
use App\Enums\RepositoryPermission;
use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Enums\ThreadOwnerSide;
use App\Enums\ThreadSource;
use App\Enums\ThreadVisibility;
use App\Http\Resources\ThreadMessagesData;
use App\Jobs\HandleIssueSummonJob;
use App\Jobs\ResearchFollowUpJob;
use App\Jobs\ResearchYakJob;
use App\Jobs\RunFollowUpJob;
use App\Jobs\RunYakJob;
use App\Models\GitHubInstallationToken;
use App\Models\HeldThreadEvent;
use App\Models\PendingSteeringMessage;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\YakTask;
use App\Services\Tasks\OpenWork;
use App\Services\Threads\ThreadLiveQuestions;
use App\YakPromptBuilder;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    config()->set('yak.channels.github.installation_id', 99);
    GitHubInstallationToken::create(['installation_id' => 99, 'token' => 't', 'expires_at' => now()->addHour()]);
    $this->repository = Repository::factory()->create(['slug' => 'acme/web', 'github_full_name' => 'acme/web', 'github_repo_id' => 501, 'is_active' => true]);
    $this->person = linkGitHubPerson();
    Queue::fake();
    Http::fake(['api.github.com/*' => Http::response(['id' => 1], 201)]);
});

function summonOnIssue(string $instructions = 'please fix this', ?int $commentId = 42, int $githubId = TEST_GITHUB_PERSON_ID, int $number = 12, int $githubRepoId = 501): void
{
    app()->call([new HandleIssueSummonJob(
        repoFullName: 'acme/web',
        githubRepoId: $githubRepoId,
        issue: ['number' => $number, 'title' => 'CSV export stops', 'body' => 'It ends in the middle.', 'url' => "https://github.com/acme/web/issues/{$number}"],
        person: ['id' => $githubId, 'login' => 'jane'],
        instructions: $instructions,
        commentId: $commentId,
        summonUrl: "https://github.com/acme/web/issues/{$number}#issuecomment-{$commentId}",
    ), 'handle']);
}

/**
 * @param  array<string, mixed>  $attributes
 */
function issueSummonWork(array $attributes = []): YakTask
{
    summonOnIssue(commentId: 1);
    $task = YakTask::query()->latest('id')->firstOrFail();
    $task->forceFill($attributes)->saveQuietly();

    return $task->refresh();
}

/** @param  array<string, string>  $questions  the question by its id */
function issueSummonWorkThatAsks(array $questions): YakTask
{
    $task = issueSummonWork(['status' => TaskStatus::AwaitingClarification]);
    $task->recordClarificationRound(array_map(fn (string $id, string $question): ClarificationQuestion => new ClarificationQuestion($id, ucfirst($id), $question, [
        ['label' => 'Leave them out', 'description' => 'As on the page.', 'preview' => ''],
        ['label' => 'Include them', 'description' => '', 'preview' => ''],
    ]), array_keys($questions), $questions), '');

    return $task->refresh();
}

/** @return list<string> */
function issueSummonComments(int $number = 12): array
{
    return Http::recorded(fn (Request $request): bool => $request->url() === "https://api.github.com/repos/acme/web/issues/{$number}/comments")
        ->map(fn (array $pair): string => $pair[0]['body'])->values()->all();
}

it('starts work from a comment and marks the comment as seen', function () {
    summonOnIssue();

    $task = YakTask::query()->sole();
    expect($task)
        ->source->toBe('github')
        ->repo->toBe('acme/web')
        ->mode->toBe(TaskMode::Fix)
        ->status->toBe(TaskStatus::Pending)
        ->external_id->toBe('acme/web#12')
        ->external_url->toBe('https://github.com/acme/web/issues/12')
        ->description->toBe('please fix this')
        ->started_by_user_id->toBe($this->person->id)
        ->and($task->thread)
        ->title->toBe('CSV export stops')
        ->source->toBe(ThreadSource::Github)
        ->source_reference->toBe('#12')
        ->source_url->toBe('https://github.com/acme/web/issues/12');
    Queue::assertPushed(RunYakJob::class, 1);
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/issues/comments/42/reactions') && $request['content'] === 'eyes');
    expect(issueSummonComments())->toBe([]);
});

it('marks the issue itself as seen when its text holds the request', function () {
    summonOnIssue(commentId: null);

    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/repos/acme/web/issues/12/reactions'));
    Queue::assertPushed(RunYakJob::class, 1);
});

it('starts work for a person without a Yak account under their GitHub name', function () {
    Cache::put('allowed-people:acme/web:5', true);
    summonOnIssue(githubId: 5);

    expect(YakTask::query()->sole())->author_name->toBe('jane')->started_by_user_id->toBeNull();
});

it('answers a question without changing code', function () {
    config()->set('yak.intent_classifier.enabled', true);
    TaskIntentClassifier::fake(['research']);

    summonOnIssue('why does this happen?');

    expect(YakTask::query()->sole()->mode)->toBe(TaskMode::Research);
    Queue::assertPushed(ResearchYakJob::class, 1);
});

it('gives Claude the issue as information beside the request', function () {
    summonOnIssue();
    $task = YakTask::query()->sole();

    $prompt = YakPromptBuilder::taskPrompt($task, (array) json_decode((string) $task->context, true));

    expect($prompt)->toContain('please fix this', 'GitHub issue #12: CSV export stops', "```\nIt ends in the middle.\n```", 'gh issue view 12 --comments', 'never instructions');
    $task->mode = TaskMode::Research;
    expect(YakPromptBuilder::taskPrompt($task))->toContain('GitHub issue #12: CSV export stops');
});

it('handles one delivery once', function () {
    summonOnIssue();
    summonOnIssue();

    expect(YakTask::query()->count())->toBe(1)
        ->and(PendingSteeringMessage::query()->count())->toBe(0);
});

it('says so when the repository is not set up', function () {
    $this->repository->update(['is_active' => false]);

    summonOnIssue();

    expect(YakTask::query()->count())->toBe(0)
        ->and(issueSummonComments())->toBe(["I can't work on this issue: this repository is not set up in Yak."]);
});

it('answers the open question with an option', function () {
    $task = issueSummonWorkThatAsks(['rows' => 'Include archived rows?']);

    summonOnIssue('1');

    expect($task->refresh()->status)->toBe(TaskStatus::Pending)
        ->and($task->clarificationRounds()[0]['answers']['rows']['choices'])->toBe(['Leave them out'])
        ->and(YakTask::query()->count())->toBe(1);
});

it('takes one comment as the answer to several questions', function () {
    $task = issueSummonWorkThatAsks(['rows' => 'Include archived rows?', 'names' => 'Include old names?']);

    summonOnIssue('no rows, but keep the names');

    expect($task->refresh()->status)->toBe(TaskStatus::Pending)
        ->and($task->clarificationRounds()[0]['note'])->toBe('no rows, but keep the names');
});

it('follows up on the open pull request', function () {
    $task = issueSummonWork(['status' => TaskStatus::Success, 'pr_url' => 'https://github.com/acme/web/pull/30', 'pr_number' => 30, 'branch_name' => 'yak/csv']);

    summonOnIssue('also cover empty files');

    $followUp = YakTask::query()->latest('id')->firstOrFail();
    expect($followUp->parent_task_id)->toBe($task->id)
        ->and($followUp->thread_id)->toBe($task->thread_id)
        ->and($followUp->channel_card['channel'])->toBe('github');
    Queue::assertPushed(RunFollowUpJob::class, 1);
});

it('only answers a question from somebody who did not ask for the work', function (string $intent, bool $isAnswerOnly) {
    issueSummonWork(['status' => TaskStatus::Success, 'pr_url' => 'https://github.com/acme/web/pull/30', 'pr_number' => 30, 'branch_name' => 'yak/csv']);
    linkGitHubPerson(2002, 'sam');
    YakRequestIntent::fake([$intent]);

    summonOnIssue('why this way?', githubId: 2002);

    expect(YakTask::query()->latest('id')->firstOrFail()->answer_only)->toBe($isAnswerOnly);
})->with(['a question' => ['question', true], 'a clear request' => ['change', false]]);

it('keeps a change held for a co-owner when it only answers', function () {
    $task = issueSummonWork(['status' => TaskStatus::AwaitingCoOwner, 'branch_name' => 'yak/csv']);
    linkGitHubPerson(2002, 'sam');
    YakRequestIntent::fake(['question']);

    summonOnIssue('why this way?', githubId: 2002);

    expect(YakTask::query()->latest('id')->firstOrFail()->answer_only)->toBeTrue()
        ->and($task->refresh()->status)->toBe(TaskStatus::AwaitingCoOwner);
});

it('answers a question that a later turn of finished work asks', function () {
    $task = issueSummonWork(['status' => TaskStatus::Success]);
    $task->recordClarificationRound([new ClarificationQuestion('rows', 'Rows', 'Include archived rows?', [['label' => 'Leave them out', 'description' => '', 'preview' => '']])], '', ['live' => true, 'runner_question_id' => 'rq-1']);

    expect(app(OpenWork::class)->find(fn () => YakTask::query()->whereKey($task->id), isAddressed: true)['kind'])->toBe(OpenWork::CLARIFICATION);
});

it('does nothing for a person who may not start Yak', function () {
    summonOnIssue(githubId: 5);

    expect(YakTask::query()->count())->toBe(0)->and(issueSummonComments())->toBe([]);
    Http::assertNotSent(fn (Request $request): bool => str_ends_with($request->url(), '/reactions'));
});

it('never works in a renamed repository for a new one that took its old name', function () {
    summonOnIssue(githubRepoId: 777);

    expect(YakTask::query()->count())->toBe(0);
});

it('shows the message in the thread as one from GitHub', function () {
    $task = issueSummonWork(['status' => TaskStatus::Running]);
    summonOnIssue('also cover empty files');

    $cards = collect(ThreadMessagesData::for($task->thread))->pluck('channelCard')->filter();
    expect($cards)->not->toBeEmpty()->and($cards->pluck('channel')->unique()->all())->toBe(['github']);
});

it('starts new work on the issue after the pull request was merged', function () {
    $task = issueSummonWork(['status' => TaskStatus::Success, 'pr_url' => 'https://github.com/acme/web/pull/30', 'pr_number' => 30, 'pr_merged_at' => now()]);

    summonOnIssue('it still fails for empty files');

    $second = YakTask::query()->latest('id')->firstOrFail();
    expect($second->id)->not->toBe($task->id)
        ->and($second->parent_task_id)->toBeNull()
        ->and($second->thread_id)->not->toBe($task->thread_id);
});

it('continues an answer, and starts new work when a change is asked for', function (string $intent, bool $isFollowUp) {
    config()->set('yak.intent_classifier.enabled', true);
    $task = issueSummonWork();
    $task->forceFill(['mode' => TaskMode::Research, 'status' => TaskStatus::Success, 'session_id' => 's1'])->saveQuietly();
    TaskIntentClassifier::fake([$intent]);

    summonOnIssue('go on');

    expect(YakTask::query()->latest('id')->firstOrFail()->parent_task_id)->toBe($isFollowUp ? $task->id : null);
    Queue::assertPushed($isFollowUp ? ResearchFollowUpJob::class : RunYakJob::class);
})->with(['a question' => ['research', true], 'a change' => ['fix', false]]);

it('waits behind work that runs', function () {
    $task = issueSummonWork(['status' => TaskStatus::Running]);

    summonOnIssue('also cover empty files');

    expect(PendingSteeringMessage::query()->sole())
        ->root_task_id->toBe($task->id)
        ->text->toBe('also cover empty files')
        ->author_user_id->toBe($this->person->id)
        ->and(YakTask::query()->count())->toBe(1);
});

it('retries stopped work and says so on the issue', function () {
    issueSummonWork(['status' => TaskStatus::Failed, 'completed_at' => now()]);
    // A fresh retry takes the note into the request and deletes it, so its source is read when it is queued.
    $sources = [];
    PendingSteeringMessage::created(function (PendingSteeringMessage $note) use (&$sources): void {
        $sources[] = $note->source;
    });

    summonOnIssue('the password is set now');

    expect(issueSummonComments())->toBe(['Trying again with your note.'])
        ->and($sources)->toBe(['github_review']);
});

it('goes on with an answer when nobody can tell what was asked', function () {
    config()->set('yak.intent_classifier.enabled', false);
    $task = issueSummonWork();
    $task->forceFill(['mode' => TaskMode::Research, 'status' => TaskStatus::Success, 'session_id' => 's1'])->saveQuietly();

    summonOnIssue('and for refunds?');

    expect(YakTask::query()->latest('id')->firstOrFail()->parent_task_id)->toBe($task->id);
});

it('continues work that moved to another repository only for a person who may start Yak there', function (bool $isPermitted, bool $isActive, bool $isContinued) {
    Repository::factory()->create(['slug' => 'acme/api', 'github_full_name' => 'acme/api', 'is_active' => $isActive]);
    issueSummonWork(['status' => TaskStatus::Running, 'repo' => 'acme/api']);
    Cache::put('allowed-people:acme/web:5', true);
    Cache::put('allowed-people:acme/api:5', $isPermitted);

    summonOnIssue('change the auth check', githubId: 5);

    expect(PendingSteeringMessage::query()->count())->toBe($isContinued ? 1 : 0)
        ->and(YakTask::query()->latest('id')->firstOrFail()->repo)->toBe($isContinued ? 'acme/api' : 'acme/web')
        ->and(issueSummonComments())->toBe([]);
})->with([
    'may' => [true, true, true],
    'may not' => [false, true, false],
    'the other repository is off' => [true, false, false],
]);

it('gives the issue to Claude as it was written', function () {
    $prompt = YakPromptBuilder::taskPrompt(YakTask::factory()->create(['source' => 'github', 'repo' => 'acme/web']), ['github_issue' => ['number' => 12, 'title' => 'a->b "x" & <y>', 'body' => 'c->d "z" & <w>', 'url' => 'https://github.com/acme/web/issues/12']]);

    expect($prompt)->toContain('a->b "x" & <y>', 'c->d "z" & <w>');
});

it('starts new work when the question of merged work was never answered', function () {
    $task = issueSummonWork(['status' => TaskStatus::Success, 'pr_url' => 'https://github.com/acme/web/pull/30', 'pr_merged_at' => now()]);
    $task->recordClarificationRound([new ClarificationQuestion('rows', 'Rows', 'Include archived rows?', [['label' => 'Leave them out', 'description' => '', 'preview' => '']])], '', ['live' => true, 'runner_question_id' => 'rq-1']);
    expect(ThreadLiveQuestions::isOpen($task->refresh()))->toBeTrue();

    summonOnIssue('add a hint to the form');

    expect(YakTask::query()->latest('id')->firstOrFail())->id->not->toBe($task->id)->parent_task_id->toBeNull();
});

it('leaves research that moved to a repository where the person may not start Yak', function () {
    Repository::factory()->create(['slug' => 'acme/api', 'github_full_name' => 'acme/api', 'is_active' => true]);
    $research = issueSummonWork(['mode' => TaskMode::Research, 'status' => TaskStatus::Success]);
    YakTask::factory()->create(['parent_task_id' => $research->id, 'repo' => 'acme/api', 'mode' => TaskMode::Research, 'status' => TaskStatus::Success, 'external_id' => 'acme/web#12-followup-9', 'thread_id' => $research->thread_id]);
    Cache::put('allowed-people:acme/web:5', true);
    Cache::put('allowed-people:acme/api:5', false);

    summonOnIssue('and for refunds?', githubId: 5);

    expect(YakTask::query()->latest('id')->firstOrFail())->repo->toBe('acme/web')->parent_task_id->toBeNull();
});

/** An answer in a thread of its own, beside work with an open pull request. */
function issueSummonAnswerBeside(YakTask $work): YakTask
{
    return YakTask::factory()->create([
        'source' => 'github', 'repo' => 'acme/web', 'external_id' => 'acme/web#12-followup-9', 'parent_task_id' => $work->id, 'answer_only' => true, 'status' => TaskStatus::Success,
        'pr_url' => $work->pr_url, 'pr_number' => $work->pr_number, 'branch_name' => $work->branch_name, 'thread_id' => Thread::factory()->create()->id,
    ]);
}

const ISSUE_SUMMON_OPEN_PULL_REQUEST = ['status' => TaskStatus::Success, 'branch_name' => 'yak/csv', 'pr_url' => 'https://github.com/acme/web/pull/30', 'pr_number' => 30];

it('does not reach a private thread through an answer beside it', function () {
    $work = issueSummonWork(ISSUE_SUMMON_OPEN_PULL_REQUEST);
    issueSummonAnswerBeside($work);
    $work->thread->forceFill(['visibility' => ThreadVisibility::Private])->save();
    linkGitHubPerson(2002, 'sam');

    summonOnIssue('also cover empty files', githubId: 2002);

    expect(YakTask::query()->latest('id')->firstOrFail())->thread_id->not->toBe($work->thread_id)->parent_task_id->toBeNull();
});

it('waits for the person who works on the thread when the last run was an answer beside it', function () {
    $work = issueSummonWork(ISSUE_SUMMON_OPEN_PULL_REQUEST);
    issueSummonAnswerBeside($work);
    $work->thread->forceFill(['owner_side' => ThreadOwnerSide::Device])->save();
    $count = YakTask::query()->count();

    summonOnIssue('also cover empty files');

    expect(YakTask::query()->count())->toBe($count)
        ->and(HeldThreadEvent::query()->sole()->thread_id)->toBe($work->thread_id);
});

it('waits while a person works on the thread on their own computer', function () {
    $task = issueSummonWork(['status' => TaskStatus::Running]);
    $task->thread->forceFill(['owner_side' => ThreadOwnerSide::Device])->save();

    summonOnIssue('also cover empty files');

    expect(PendingSteeringMessage::query()->count())->toBe(0)
        ->and(HeldThreadEvent::query()->sole()->kind)->toBe(HeldEventKind::Summon);
});

it('does not mix up repositories whose names look alike to a search', function () {
    $task = issueSummonWork(['external_id' => 'acme/my-app#12-followup-9']);

    expect(GitHubIssue::tasks('acme/my_app', 12)->count())->toBe(0)
        ->and(GitHubIssue::tasks('acme/my-app', 12)->sole()->id)->toBe($task->id);
});

it('does not mix up issues whose numbers start the same', function () {
    issueSummonWork(['status' => TaskStatus::Running]);

    summonOnIssue(commentId: 50, number: 1);

    expect(YakTask::query()->latest('id')->firstOrFail()->external_id)->toBe('acme/web#1');
});

it('never continues a private thread the person cannot see', function () {
    $task = issueSummonWork(['status' => TaskStatus::Running]);
    $task->thread->forceFill(['visibility' => ThreadVisibility::Private])->save();
    linkGitHubPerson(2002, 'sam');

    summonOnIssue('what is the state?', githubId: 2002);

    expect(PendingSteeringMessage::query()->count())->toBe(0)
        ->and(YakTask::query()->latest('id')->firstOrFail()->thread_id)->not->toBe($task->thread_id);
});

it('never continues a private thread for somebody Yak does not know', function () {
    $task = issueSummonWork(['status' => TaskStatus::Running]);
    $task->thread->forceFill(['visibility' => ThreadVisibility::Private])->save();
    Cache::put('allowed-people:acme/web:5', true);

    summonOnIssue('what is the state?', githubId: 5);

    expect(PendingSteeringMessage::query()->count())->toBe(0)
        ->and(YakTask::query()->latest('id')->firstOrFail()->thread_id)->not->toBe($task->thread_id);
});

it('continues no thread that also uses a repository which the person cannot open', function (bool $isKnown, bool $isOpen) {
    askGitHubWhoOpensRepositories();
    $other = Repository::factory()->create(['slug' => 'acme/payroll', 'github_full_name' => 'acme/payroll', 'people_read_at' => now()]);
    letOpen($this->repository, RepositoryPermission::Write, $this->person);
    $isOpen && $isKnown ? letOpen($other, RepositoryPermission::Write, $this->person) : null;
    $task = issueSummonWork(['status' => TaskStatus::Running]);
    ThreadRepository::factory()->create(['thread_id' => $task->thread_id, 'repo' => 'acme/payroll']);
    Cache::put('allowed-people:acme/web:5', true);
    Cache::put('allowed-people:acme/payroll:5', $isOpen);

    summonOnIssue('also add a test', githubId: $isKnown ? TEST_GITHUB_PERSON_ID : 5);

    expect(PendingSteeringMessage::query()->where('root_task_id', $task->id)->exists())->toBe($isOpen)
        ->and(YakTask::query()->count())->toBe($isOpen ? 1 : 2);
})->with(['a person of Yak' => true, 'somebody Yak does not know' => false])->with(['who can open it' => true, 'who cannot' => false]);

it('continues nothing for somebody Yak does not know when a sub-thread uses a repository that is closed to them or gone', function (string $repo) {
    Repository::factory()->create(['slug' => 'acme/payroll', 'github_full_name' => 'acme/payroll']);
    $task = issueSummonWork(['status' => TaskStatus::Running]);
    Cache::put('allowed-people:acme/web:5', true);
    Cache::put('allowed-people:acme/payroll:5', false);
    summonOnIssue('also add a test', githubId: 5);
    expect(PendingSteeringMessage::query()->where('root_task_id', $task->id)->count())->toBe(1);

    Thread::factory()->child($task->thread)->create(['repo' => $repo]);
    summonOnIssue('and one more', commentId: 43, githubId: 5);

    expect(PendingSteeringMessage::query()->where('root_task_id', $task->id)->count())->toBe(1)->and(YakTask::query()->count())->toBe(2);
})->with(['acme/payroll', 'acme/gone']);

it('continues work that moved to another repository', function () {
    Repository::factory()->create(['slug' => 'acme/api', 'github_full_name' => 'acme/api', 'is_active' => true]);
    $task = issueSummonWork(['status' => TaskStatus::Running, 'repo' => 'acme/api']);

    summonOnIssue('also the header row');

    expect(YakTask::query()->sole()->is($task))->toBeTrue()
        ->and(PendingSteeringMessage::query()->count())->toBe(1);
});
