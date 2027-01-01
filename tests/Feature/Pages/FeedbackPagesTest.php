<?php

use App\Http\Resources\ThreadReviewsData;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;
use Database\Seeders\Redesign\FeedbackSituations;
use Tests\Support\SavedPage;

require_once __DIR__ . '/../../Support/ReviewAddressHelpers.php';

/*
 * What people say about a pull request, saved for tests/Pages/reviews/feedback.test.ts. The situations are those of the
 * demo data. UPDATE_PAGE_FIXTURES=1 saves them again.
 */
beforeEach(function (): void {
    SavedPage::start();
    $this->jane = User::factory()->withGitHub(4242, 'jane-cooper')->create(['name' => 'Jane Cooper', 'email' => 'jane@example.com', 'github_access_token' => 'token']);
    User::factory()->withGitHub(4243, 'priya-shah')->create(['name' => 'Priya Shah', 'email' => 'priya@example.com']);
    User::factory()->withGitHub(4244, 'sam-lee')->create(['name' => 'Sam Lee', 'email' => 'sam@example.com']);
    Repository::factory()->create(['slug' => 'acme/app', 'github_full_name' => 'acme/app', 'is_active' => true, 'pr_review_enabled' => true]);
    $this->thread = Thread::factory()->create(['public_id' => 'thread01', 'created_by_user_id' => $this->jane->id, 'owner_user_id' => $this->jane->id, 'title' => 'Export the audit log as CSV', 'repo' => 'acme/app']);
    YakTask::factory()->create(['thread_id' => $this->thread->id, 'description' => 'Export the audit log as CSV', 'repo' => 'acme/app', 'pr_url' => 'https://github.com/acme/app/pull/214']);
    addressPullRequest($this->thread, 214);
    $this->actingAs($this->jane);
});

it('saves what people say in each situation', function (string $situation, string $headline): void {
    (new FeedbackSituations(ThreadRepository::query()->where('pull_request_number', 214)->sole()))->build($situation);

    expect(ThreadReviewsData::for($this->thread, $this->jane)['tabs'][0]['feedback']['headline']['kind'])->toBe($headline);

    SavedPage::thread("thread/feedback/{$situation}", $this->thread, ['/threads/thread01/reviews/214/findings' => route('threads.reviews.findings', [$this->thread, 214, 'repo' => 'acme/app'])]);
})->with([
    'nobody' => ['nobody', 'nobody'],
    'asked' => ['asked', 'asked'],
    'question' => ['question', 'answer'],
    'working' => ['working', 'working'],
    'answered' => ['answered', 'ask_again'],
    'approved' => ['approved', 'approved'],
    'clash' => ['clash', 'choose'],
    'talk' => ['talk', 'answer'],
    'outside' => ['outside', 'outside'],
    'unclear' => ['unclear', 'unclear'],
    'yak' => ['yak', 'status'],
    'refused' => ['refused', 'not_posted'],
    'loading' => ['loading', 'status'],
    'failed' => ['failed', 'working'],
    'merged' => ['merged', 'closed'],
    'many' => ['many', 'answer'],
]);
