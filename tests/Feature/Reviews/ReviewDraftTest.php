<?php

use App\Channels\GitHub\AppService;
use App\Enums\RepositoryPermission;
use App\Exceptions\GitHubRequestFailed;
use App\Http\Middleware\HandleInertiaRequests;
use App\Jobs\Reviews\SubmitReviewJob;
use App\Jobs\Reviews\SyncReviewDraftJob;
use App\Models\ActionRun;
use App\Models\Repository;
use App\Models\ReviewDraft;
use App\Models\ReviewDraftComment;
use App\Models\User;
use App\Services\Linear\LinearTickets;
use App\Services\Reviews\ReviewDrafts;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\FakeReviewGitHub;

/*
 * A review while a person writes it and when they send it, against a GitHub that keeps their pending review. The sync
 * queue runs each job at once, so a request answers before and the page's next read after the job.
 */
beforeEach(function (): void {
    $this->head = str_repeat('a', 40);
    $this->jane = User::factory()->withGitHub(4242, 'jane')->create(['github_access_token' => 'gho_jane']);
    $this->repository = Repository::factory()->create(['slug' => 'acme/api', 'github_full_name' => 'acme/api']);
    $this->github = FakeReviewGitHub::start($this->head);
    $this->actingAs($this->jane);
});

const REVIEWED_FILE = 'app/Exports/InvoiceExport.php';

function writeComment(string $place, string $body, ?string $id = null, array $more = []): array
{
    return test()->putJson(route('reviews.comments.save', ['acme/api', 7, $id ?? (string) Str::uuid()]), ['place' => $place, 'body' => $body, 'head_sha' => test()->head, ...$more])->assertOk()->json();
}

/** The draft as the page reads it. */
function reviewDraft(): array
{
    return test()->get(route('reviews.show', ['acme/api', 7]), ['X-Inertia' => 'true', 'X-Inertia-Version' => app(HandleInertiaRequests::class)->version(request()), 'X-Inertia-Partial-Component' => 'Reviews/Show', 'X-Inertia-Partial-Data' => 'draft,actionRuns'])->assertOk()->json('props');
}

function sendReview(string $event, string $message = ''): array
{
    test()->postJson(route('reviews.submit', ['acme/api', 7]), ['event' => $event, 'message' => $message, 'head_sha' => test()->head])->assertStatus(202);

    return reviewDraft()['actionRuns']['submit'];
}

it('puts a comment on a line into the one pending review on GitHub', function (): void {
    writeComment('code:' . REVIEWED_FILE . ':RIGHT:18', 'First', more: ['start_line' => 16]);
    writeComment('code:' . REVIEWED_FILE . ':LEFT:3', 'Second');

    expect($this->github->pending['comments'])->toMatchArray([
        ['id' => 'PRRC_2', 'path' => REVIEWED_FILE, 'side' => 'RIGHT', 'line' => 18, 'startLine' => 16, 'body' => 'First'],
        ['id' => 'PRRC_3', 'path' => REVIEWED_FILE, 'side' => 'LEFT', 'line' => 3, 'startLine' => null, 'body' => 'Second'],
    ])
        ->and($this->github->mutations)->toBe(['addPullRequestReview', 'addPullRequestReviewThread', 'addPullRequestReviewThread'])
        ->and(ReviewDraftComment::query()->count())->toBe(0)
        ->and(reviewDraft()['draft']['comments'])->toBe([
            ['id' => 'PRRC_2', 'place' => 'code:' . REVIEWED_FILE . ':RIGHT:18', 'startLine' => 16, 'headSha' => $this->head, 'body' => 'First', 'quote' => null, 'state' => 'saved', 'error' => null],
            ['id' => 'PRRC_3', 'place' => 'code:' . REVIEWED_FILE . ':LEFT:3', 'startLine' => null, 'headSha' => $this->head, 'body' => 'Second', 'quote' => null, 'state' => 'saved', 'error' => null],
        ]);
});

it('sends the same words again for another line of the same file', function (): void {
    foreach (['RIGHT:4', 'RIGHT:9', 'LEFT:9'] as $line) {
        writeComment('code:' . REVIEWED_FILE . ":{$line}", 'Same here');
    }

    expect(array_map(fn (array $comment): string => "{$comment['side']}:{$comment['line']}", $this->github->pending['comments']))->toBe(['RIGHT:4', 'RIGHT:9', 'LEFT:9'])
        ->and(reviewDraft()['draft']['comments'])->toHaveCount(3);
});

it('uses the pending review a person started on GitHub, and changes and deletes its comments', function (): void {
    $this->github->pending = ['id' => 'PRR_theirs', 'comments' => [
        ['id' => 'PRRC_a', 'path' => REVIEWED_FILE, 'side' => 'RIGHT', 'line' => 4, 'startLine' => null, 'body' => 'From GitHub'],
        ['id' => 'PRRC_b', 'path' => REVIEWED_FILE, 'side' => 'RIGHT', 'line' => 5, 'startLine' => null, 'body' => 'Not needed'],
    ]];

    writeComment('code:' . REVIEWED_FILE . ':RIGHT:4', 'Changed in Yak', 'PRRC_a');
    $this->deleteJson(route('reviews.comments.delete', ['acme/api', 7, 'PRRC_b']))->assertOk();
    writeComment('code:' . REVIEWED_FILE . ':RIGHT:9', 'New');

    expect($this->github->mutations)->toBe(['updatePullRequestReviewComment', 'deletePullRequestReviewComment', 'addPullRequestReviewThread'])
        ->and(array_column(reviewDraft()['draft']['comments'], 'body'))->toBe(['Changed in Yak', 'New']);
});

it('finds a comment by the name the page gave it after GitHub took it', function (): void {
    $id = (string) Str::uuid();
    writeComment('code:' . REVIEWED_FILE . ':RIGHT:4', 'First text', $id);
    writeComment('code:' . REVIEWED_FILE . ':RIGHT:4', 'Second text', $id);

    expect(array_column($this->github->pending['comments'], 'body'))->toBe(['Second text']);

    $this->deleteJson(route('reviews.comments.delete', ['acme/api', 7, $id]))->assertOk();

    expect($this->github->pending['comments'])->toBe([]);
});

it('keeps in Yak what GitHub has no line for, and sends it in the text of the review with its place', function (): void {
    $this->github->missingLines = [90];
    linearIssueOfTeam('ENG-12', isPrivate: false);
    app(LinearTickets::class)->readForReview($this->jane, 'ENG-12');
    writeComment('code:' . REVIEWED_FILE . ':RIGHT:4', 'On a line');
    writeComment('pr:3', 'Which day?', more: ['quote' => 'One row for each invoice']);
    writeComment('issue:ENG-12:1', 'The issue says month.', more: ['quote' => 'Per month']);
    writeComment('video:102', 'Too fast.');
    writeComment('code:' . REVIEWED_FILE . ':RIGHT:90', 'Far below the change.');

    expect(array_column(reviewDraft()['draft']['comments'], 'state'))->toBe(['saved', 'kept', 'kept', 'kept', 'kept']);

    $run = sendReview('REQUEST_CHANGES', 'Two questions.');

    expect($run)->toMatchArray(['status' => 'done', 'result' => ['event' => 'REQUEST_CHANGES', 'url' => 'https://github.com/acme/api/pull/7#pullrequestreview-1', 'comments' => 5]])
        ->and($this->github->sent)->toHaveCount(1)
        ->and($this->github->sent[0])->toMatchArray(['state' => 'CHANGES_REQUESTED', 'comments' => 1, 'body' => "Two questions.\n\n**On the description, line 3**\n\n> One row for each invoice\n\nWhich day?\n\n**On ENG-12, line 1**\n\n> Per month\n\nThe issue says month.\n\n**On the video at 1:42**\n\nToo fast.\n\n**On `app/Exports/InvoiceExport.php`, line 90**\n\nFar below the change."])
        ->and(reviewDraft()['draft']['comments'])->toBe([]);
});

it('does not name the issue or quote it where people read who cannot open it', function (string $visibility, bool $isPrivate, bool $isRead = true): void {
    $this->repository->forceFill(['github_visibility' => $visibility])->save();
    linearIssueOfTeam('ENG-12', $isPrivate, ['ENG']);

    if ($isRead) {
        app(LinearTickets::class)->readForReview($this->jane, 'ENG-12');
    }

    writeComment('issue:ENG-12:1', 'Per month, please.', more: ['quote' => 'Private words']);

    sendReview('COMMENT');

    expect($this->github->sent[0]['body'])->toBe("**On the issue, line 1**\n\nPer month, please.");
})->with(['a public pull request' => ['public', false], 'an issue of a private team' => ['private', true], 'an issue Yak never read' => ['private', false, false]]);

it('starts a review of its own for an outcome without comments', function (): void {
    expect(sendReview('APPROVE')['status'])->toBe('done')
        ->and($this->github->mutations)->toBe(['addPullRequestReview'])
        ->and($this->github->sent[0])->toMatchArray(['state' => 'APPROVED', 'body' => '']);
});

it('sends no comment review that says nothing', function (): void {
    expect(sendReview('COMMENT'))->toMatchArray(['status' => 'failed', 'message' => 'Write a comment or a message first.'])
        ->and($this->github->sent)->toBe([]);
});

it('loses nothing when GitHub refuses the review', function (): void {
    writeComment('code:' . REVIEWED_FILE . ':RIGHT:4', 'On a line');
    writeComment('all', 'In general');
    $this->github->refuse('submitPullRequestReview', 'Review cannot be submitted.');

    expect(sendReview('APPROVE'))->toMatchArray(['status' => 'failed', 'message' => 'Review cannot be submitted.'])
        ->and(array_column(reviewDraft()['draft']['comments'], 'body'))->toBe(['On a line', 'In general']);

    $this->github->accept();

    expect(sendReview('APPROVE')['status'])->toBe('done')
        ->and($this->github->sent)->toHaveCount(1);
});

it('takes an earlier review for no proof that a refused one was sent', function (): void {
    sendReview('COMMENT', 'An earlier review.');
    writeComment('code:' . REVIEWED_FILE . ':RIGHT:4', 'On a line');
    writeComment('all', 'In general');
    $this->github->refuse('submitPullRequestReview', 'Review cannot be submitted.');

    expect(sendReview('APPROVE'))->toMatchArray(['status' => 'failed', 'message' => 'Review cannot be submitted.'])
        ->and(array_column(reviewDraft()['draft']['comments'], 'body'))->toBe(['On a line', 'In general']);
});

it('keeps what the person writes while the review goes out', function (): void {
    writeComment('all', 'Goes out');
    writeComment('pr:1', 'Old words');
    writeComment('pr:3', 'Goes out too');
    $this->github->during = function (string $mutation): void {
        if ($mutation === 'addPullRequestReview') {
            ReviewDraftComment::query()->where('body', 'Old words')->update(['body' => 'New words']);
            ReviewDraft::query()->sole()->comments()->create(['uuid' => (string) Str::uuid(), 'place' => 'all', 'body' => 'Too late', 'state' => ReviewDraftComment::KEPT]);
        }
    };

    expect(sendReview('COMMENT')['status'])->toBe('done')
        ->and($this->github->sent[0]['body'])->toContain('Goes out', 'Old words', 'Goes out too')->not->toContain('Too late')
        ->and(array_column(reviewDraft()['draft']['comments'], 'body'))->toBe(['New words', 'Too late']);
});

it('keeps what the person changes in a comment while a job sends that comment', function (?string $newBody): void {
    Queue::fake();
    $id = (string) Str::uuid();
    writeComment('code:' . REVIEWED_FILE . ':RIGHT:4', 'Use the Id', $id);
    $this->github->during = function (string $mutation) use ($id, $newBody): void {
        if ($mutation === 'addPullRequestReviewThread') {
            $newBody === null
                ? $this->deleteJson(route('reviews.comments.delete', ['acme/api', 7, $id]))->assertOk()
                : writeComment('code:' . REVIEWED_FILE . ':RIGHT:4', $newBody, $id);
        }
    };

    // The first job sends the old words, and the next one what the person did meanwhile.
    app(ReviewDrafts::class)->flush(ReviewDraft::query()->sole());
    app(ReviewDrafts::class)->flush(ReviewDraft::query()->sole());

    expect(array_column($this->github->pending['comments'], 'body'))->toBe($newBody === null ? [] : [$newBody])
        ->and(ReviewDraftComment::query()->exists())->toBeFalse();
})->with(['other words' => 'Use the ID', 'a deletion' => null]);

it('comes back later while another job works on the review, and fails no comment for that', function (): void {
    Queue::fake();
    writeComment('code:' . REVIEWED_FILE . ':RIGHT:4', 'On a line');
    $job = Queue::pushed(SyncReviewDraftJob::class)->sole();
    $lock = Cache::lock("review-draft:{$job->draftId}", 60);
    $lock->get();
    Queue::fake();

    $job->handle(app(ReviewDrafts::class));

    Queue::assertPushed(SyncReviewDraftJob::class, fn (SyncReviewDraftJob $next): bool => $next->draftId === $job->draftId && $next->delay > 0);
    expect(ReviewDraftComment::query()->sole()->state)->toBe(ReviewDraftComment::SAVING);

    $lock->release();
    $job->handle(app(ReviewDrafts::class));

    expect(array_column($this->github->pending['comments'], 'body'))->toBe(['On a line']);
});

it('does not send a review twice when only the answer of GitHub was lost', function (): void {
    writeComment('code:' . REVIEWED_FILE . ':RIGHT:4', 'On a line');
    $this->github->refuse('submitPullRequestReview', 'GitHub did not answer.', isDone: true);

    expect(sendReview('COMMENT'))->toMatchArray(['status' => 'done'])
        ->and($this->github->sent)->toHaveCount(1);
});

it('shows a review as on its way for as long as its job can run, also after a wait in the queue', function (): void {
    Queue::fake();
    $this->postJson(route('reviews.submit', ['acme/api', 7]), ['event' => 'APPROVE', 'head_sha' => $this->head])->assertStatus(202);
    $this->travel(140)->seconds();
    $whileSending = null;
    $this->github->during = function () use (&$whileSending): void {
        $this->travel(SubmitReviewJob::TIMEOUT_SECONDS)->seconds();
        $whileSending = reviewDraft()['actionRuns']['submit']['status'];
    };

    Queue::pushed(SubmitReviewJob::class)->sole()->handle();

    expect($whileSending)->toBe('pending')
        ->and(reviewDraft()['actionRuns']['submit']['status'])->toBe('done');
});

it('keeps a comment GitHub refused, with the reason, and sends it on the next try without a duplicate', function (): void {
    $id = (string) Str::uuid();
    $place = 'code:' . REVIEWED_FILE . ':RIGHT:4';
    $this->github->refuse('addPullRequestReviewThread', 'Something went wrong.', isDone: true);
    writeComment($place, 'Kept', $id);

    expect(reviewDraft()['draft']['comments'])->toHaveCount(2)
        ->and(collect(reviewDraft()['draft']['comments'])->firstWhere('id', $id))->toMatchArray(['state' => 'failed', 'error' => 'Something went wrong.'])
        ->and(sendReview('APPROVE'))->toMatchArray(['status' => 'failed', 'message' => 'GitHub did not take one of your comments. Change it, delete it or try again.']);

    $this->github->accept();
    writeComment($place, 'Kept', $id);

    expect($this->github->pending['comments'])->toHaveCount(1)
        ->and(reviewDraft()['draft']['comments'])->toHaveCount(1);
});

it('says when GitHub did not delete a comment, and forgets a deletion of which only the answer was lost', function (bool $isDone): void {
    $this->github->pending = ['id' => 'PRR_theirs', 'comments' => [
        ['id' => 'PRRC_a', 'path' => REVIEWED_FILE, 'side' => 'RIGHT', 'line' => 4, 'startLine' => null, 'body' => 'Not needed'],
    ]];
    $this->github->refuse('deletePullRequestReviewComment', 'GitHub did not answer.', isDone: $isDone);
    $this->deleteJson(route('reviews.comments.delete', ['acme/api', 7, 'PRRC_a']))->assertOk();

    expect(array_column(reviewDraft()['draft']['comments'], 'state'))->toBe($isDone ? [] : ['delete_failed'])
        ->and(sendReview('APPROVE')['status'])->toBe($isDone ? 'done' : 'failed');
})->with(['still there' => false, 'gone' => true]);

it('keeps everything when the person has no GitHub token any more', function (): void {
    $this->jane->forceFill(['github_access_token' => null])->save();
    writeComment('code:' . REVIEWED_FILE . ':RIGHT:4', 'Kept');
    $this->putJson(route('reviews.viewed', ['acme/api', 7]), ['paths' => [REVIEWED_FILE], 'is_viewed' => true])->assertOk();

    expect(reviewDraft()['draft'])->toMatchArray(['viewed' => [REVIEWED_FILE => 'viewed'], 'viewedError' => 'Connect your GitHub account to do this as yourself.'])
        ->and(reviewDraft()['draft']['comments'][0])->toMatchArray(['body' => 'Kept', 'state' => 'failed']);
});

it('puts a comment on a file that changed since into the text, and one on another file on its line', function (): void {
    $this->github->pull['headRefOid'] = str_repeat('b', 40);
    $this->mock(AppService::class, function ($github): void {
        $github->shouldReceive('isAncestor')->andReturn(true);
        $github->shouldReceive('installationClient')->andReturnUsing(fn () => Http::withToken('app'));
        $github->shouldReceive('compareForReview')->andReturn(['commits' => [], 'files' => [['path' => REVIEWED_FILE, 'oldPath' => null, 'status' => 'modified', 'additions' => 1, 'deletions' => 0, 'patch' => null]], 'isTruncated' => false]);
    });

    writeComment('code:' . REVIEWED_FILE . ':RIGHT:4', 'Old line');
    writeComment('code:tests/Feature/InvoiceExportTest.php:RIGHT:9', 'Same line');

    expect(array_column($this->github->pending['comments'], 'body'))->toBe(['Same line'])
        ->and(ReviewDraftComment::query()->sole())->toMatchArray(['body' => 'Old line', 'state' => 'kept'])
        ->and(sendReview('APPROVE')['status'])->toBe('done')
        // The review is of the commit the person read, not of the one that came after it.
        ->and($this->github->sent[0]['commit'])->toBe(['oid' => $this->head]);
});

it('starts the review on the newest commit on screen, also for a comment on an older one', function (): void {
    $older = str_repeat('b', 40);
    $this->mock(AppService::class, function ($github): void {
        $github->shouldReceive('isAncestor')->andReturn(true);
        $github->shouldReceive('compareForReview')->andReturn(['commits' => [], 'files' => [], 'isTruncated' => false]);
    });

    writeComment('code:' . REVIEWED_FILE . ':RIGHT:4', 'On an older commit', more: ['head_sha' => $older, 'page_sha' => $this->head]);

    expect($this->github->pending)->toMatchArray(['commit' => $this->head])
        ->and(array_column($this->github->pending['comments'], 'body'))->toBe(['On an older commit']);
});

it('marks files as viewed on GitHub and takes marks back', function (): void {
    $this->putJson(route('reviews.viewed', ['acme/api', 7]), ['paths' => [REVIEWED_FILE], 'is_viewed' => true])->assertOk()->assertJsonPath('viewed', [REVIEWED_FILE => 'viewed', 'tests/Feature/InvoiceExportTest.php' => 'viewed']);
    $this->putJson(route('reviews.viewed', ['acme/api', 7]), ['paths' => ['tests/Feature/InvoiceExportTest.php'], 'is_viewed' => false])->assertOk();

    expect($this->github->files)->toBe([REVIEWED_FILE => 'VIEWED', 'tests/Feature/InvoiceExportTest.php' => 'UNVIEWED'])
        ->and(reviewDraft()['draft'])->toMatchArray(['viewed' => [REVIEWED_FILE => 'viewed'], 'viewedError' => null])
        ->and(ReviewDraft::query()->sole()->viewed_changes)->toBeNull();
});

it('marks a file whose name is a number, and keeps it beside other marks', function (): void {
    Queue::fake();
    $this->putJson(route('reviews.viewed', ['acme/api', 7]), ['paths' => ['404'], 'is_viewed' => true])->assertOk();
    $this->putJson(route('reviews.viewed', ['acme/api', 7]), ['paths' => ['500', REVIEWED_FILE], 'is_viewed' => true])->assertOk();
    $draft = ReviewDraft::query()->sole();
    expect($draft->viewed_changes)->toBe([404 => true, 500 => true, REVIEWED_FILE => true]);
    $this->github->files = ['404' => 'UNVIEWED', '500' => 'UNVIEWED', REVIEWED_FILE => 'UNVIEWED'];

    app(ReviewDrafts::class)->flush($draft);

    expect($this->github->files)->toBe([404 => 'VIEWED', 500 => 'VIEWED', REVIEWED_FILE => 'VIEWED'])->and($draft->refresh()->viewed_changes)->toBeNull();
});

it('keeps the longest comment that the page takes', function (): void {
    $body = str_repeat('✓', 60_000);
    writeComment('all', $body);

    expect(ReviewDraftComment::query()->sole()->body)->toBe($body);
});

it('keeps the marks and says why when GitHub does not take them', function (): void {
    $this->github->refuse('markFileAsViewed', 'GitHub did not answer.');
    $this->putJson(route('reviews.viewed', ['acme/api', 7]), ['paths' => [REVIEWED_FILE], 'is_viewed' => true])->assertOk();

    expect(reviewDraft()['draft'])->toMatchArray(['viewedError' => 'GitHub did not answer.'])
        ->and(reviewDraft()['draft']['viewed'])->toHaveKey(REVIEWED_FILE);
});

it('keeps the mark that GitHub refused among others for another try', function (): void {
    $this->github->refusedFiles = [REVIEWED_FILE];
    $this->putJson(route('reviews.viewed', ['acme/api', 7]), ['paths' => [REVIEWED_FILE, 'docs/exports.md'], 'is_viewed' => true])->assertOk();

    expect($this->github->files)->toMatchArray([REVIEWED_FILE => 'UNVIEWED', 'docs/exports.md' => 'VIEWED'])
        ->and(ReviewDraft::query()->sole())->toMatchArray(['viewed_changes' => [REVIEWED_FILE => true], 'viewed_error' => 'GitHub refused the mark of ' . REVIEWED_FILE . '.']);

    // "Try again" sends every file that the page shows as viewed.
    $shown = array_keys(array_filter(reviewDraft()['draft']['viewed'], fn (string $state): bool => $state === 'viewed'));
    expect($shown)->toContain(REVIEWED_FILE);
    $this->github->refusedFiles = [];
    $this->putJson(route('reviews.viewed', ['acme/api', 7]), ['paths' => $shown, 'is_viewed' => true])->assertOk();

    expect($this->github->files[REVIEWED_FILE])->toBe('VIEWED')->and(reviewDraft()['draft'])->toMatchArray(['viewedError' => null]);
});

it('forgets a mark that GitHub refused because the file left the pull request', function (): void {
    $this->github->refusedFiles = ['gone.php'];
    $this->putJson(route('reviews.viewed', ['acme/api', 7]), ['paths' => ['gone.php', REVIEWED_FILE], 'is_viewed' => true])->assertOk();

    expect($this->github->files[REVIEWED_FILE])->toBe('VIEWED')
        ->and(ReviewDraft::query()->sole())->toMatchArray(['viewed_changes' => null, 'viewed_error' => null]);
});

it('asks nothing of GitHub in the request itself', function (): void {
    Queue::fake();
    writeComment('code:' . REVIEWED_FILE . ':RIGHT:4', 'Later');
    $this->putJson(route('reviews.viewed', ['acme/api', 7]), ['paths' => [REVIEWED_FILE], 'is_viewed' => true])->assertOk();
    $this->postJson(route('reviews.submit', ['acme/api', 7]), ['event' => 'APPROVE', 'head_sha' => $this->head])->assertStatus(202);
    $this->postJson(route('reviews.submit', ['acme/api', 7]), ['event' => 'APPROVE', 'head_sha' => $this->head])->assertStatus(202);

    Http::assertNothingSent();
    Queue::assertPushed(SubmitReviewJob::class, 1);
    expect(ActionRun::query()->count())->toBe(1);
});

it('takes no comment on a place that does not exist', function (string $place): void {
    $this->putJson(route('reviews.comments.save', ['acme/api', 7, (string) Str::uuid()]), ['place' => $place, 'body' => 'Text'])->assertJsonValidationErrors('place');
})->with(['nowhere', 'code:app/File.php:left:3', 'code:app/File.php:RIGHT:0', 'issue:eng:1']);

it('is closed to a person who cannot open the repository on GitHub', function (): void {
    askGitHubWhoOpensRepositories();
    letOpen($this->repository, RepositoryPermission::Write, User::factory()->create());

    $this->get(route('reviews.show', ['acme/api', 7]))->assertNotFound();
    $this->putJson(route('reviews.viewed', ['acme/api', 7]), ['paths' => ['a'], 'is_viewed' => true])->assertNotFound();
});

it('keeps in Yak a comment the page says GitHub has no line for', function (): void {
    writeComment('code:' . REVIEWED_FILE . ':RIGHT:18', 'About a line that is gone', more: ['is_kept' => true]);

    expect($this->github->mutations)->toBe([])
        ->and(ReviewDraftComment::query()->sole()->state)->toBe(ReviewDraftComment::KEPT);
});

it('keeps the text a person wrote in their pending review on GitHub', function (): void {
    $this->github->pending = ['id' => 'PRR_pending', 'commit' => $this->head, 'comments' => [], 'body' => 'Written on GitHub.'];

    sendReview('COMMENT', 'Written in Yak.');

    expect($this->github->sent[0]['body'])->toBe("Written on GitHub.\n\nWritten in Yak.");
});

it('forgets the marks GitHub took when a later request of them fails', function (): void {
    $paths = array_map(fn (int $number): string => "docs/{$number}.md", range(1, 41));
    $requests = 0;
    $this->github->during = function () use (&$requests): void {
        if (++$requests === 2) {
            throw new GitHubRequestFailed('GitHub did not answer.');
        }
    };

    $this->putJson(route('reviews.viewed', ['acme/api', 7]), ['paths' => $paths, 'is_viewed' => true])->assertOk();

    expect(ReviewDraft::query()->sole()->viewed_changes)->toBe(['docs/41.md' => true]);
});
