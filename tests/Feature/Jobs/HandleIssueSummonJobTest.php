<?php

use App\Ai\Agents\TaskIntentClassifier;
use App\DataTransferObjects\ClarificationQuestion;
use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Enums\ThreadSource;
use App\Enums\ThreadVisibility;
use App\Jobs\HandleIssueSummonJob;
use App\Jobs\ResearchFollowUpJob;
use App\Jobs\ResearchYakJob;
use App\Jobs\RunFollowUpJob;
use App\Jobs\RunYakJob;
use App\Models\GitHubInstallationToken;
use App\Models\PendingSteeringMessage;
use App\Models\Repository;
use App\Models\YakTask;
use App\YakPromptBuilder;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    config()->set('yak.channels.github.installation_id', 99);
    GitHubInstallationToken::create(['installation_id' => 99, 'token' => 't', 'expires_at' => now()->addHour()]);
    $this->repository = Repository::factory()->create(['slug' => 'acme/web', 'github_full_name' => 'acme/web', 'is_active' => true]);
    $this->person = linkGitHubPerson();
    Queue::fake();
    Http::fake(['api.github.com/*' => Http::response(['id' => 1], 201)]);
});

function summonOnIssue(string $instructions = 'please fix this', ?int $commentId = 42, int $githubId = TEST_GITHUB_PERSON_ID, int $number = 12): void
{
    app()->call([new HandleIssueSummonJob(
        repoFullName: 'acme/web',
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

    expect(YakTask::query()->count())->toBe(1);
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

    summonOnIssue('the password is set now');

    expect(issueSummonComments())->toBe(['Trying again with your note.']);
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

it('continues work that moved to another repository', function () {
    $task = issueSummonWork(['status' => TaskStatus::Running, 'repo' => 'acme/api']);

    summonOnIssue('also the header row');

    expect(YakTask::query()->sole()->is($task))->toBeTrue()
        ->and(PendingSteeringMessage::query()->count())->toBe(1);
});
