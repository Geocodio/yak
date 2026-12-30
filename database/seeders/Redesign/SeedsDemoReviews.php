<?php

namespace Database\Seeders\Redesign;

use App\Enums\DiffFileStatus;
use App\Enums\ReviewFailureKind;
use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Enums\ThreadSource;
use App\Enums\TurnMessageKind;
use App\Enums\TurnState;
use App\Models\ClaudeAccount;
use App\Models\PrReview;
use App\Models\PrReviewCandidate;
use App\Models\PrReviewComment;
use App\Models\PrReviewFinding;
use App\Models\PrReviewRating;
use App\Models\PrReviewSkip;
use App\Models\PrTeammateReview;
use App\Models\PrTeammateReviewThread;
use App\Models\Repository;
use App\Models\ReviewAddressItem;
use App\Models\ReviewAddressRound;
use App\Models\ReviewQuestionCard;
use App\Models\ReviewTuningSuggestion;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\DeepReview\DeepReviewSettings;
use App\Services\Remote\RemoteRead;
use App\Services\Threads\Reviews\ReviewAddressFlow;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Code review in threads, one state per thread: the review of each pull request of the main story, and new threads for
 * what the story does not cover (a held deep review, an address turn, a finished second round, a quick review), a
 * pull request no thread holds, ratings, tuning suggestions and a repository override. Everything is written with
 * the factories and models the page tests use, so a page reads it the way it reads the real thing. Has its own marker,
 * so a database seeded before the reviews existed gets them on the next run.
 */
trait SeedsDemoReviews
{
    private const string REVIEWS_MARKER = 'Add rate limits to the export API';

    private const string UNHELD_REPOSITORY = 'acme/payments-api';

    private const string APP_REVIEWED_SHA = 'a41c9e2000000000000000000000000000000000';

    private function demoReviews(): void
    {
        // Added later, so a database that already holds the story gets them too.
        if (! Thread::query()->withoutGlobalScopes()->where('title', 'Translate the settings page')->exists()) {
            $this->loadDemoPeople();
            DB::transaction(fn () => $this->reviewsBeforeAndAfter());
        }

        if (! Thread::query()->withoutGlobalScopes()->where('title', FeedbackSituations::TITLES['nobody'])->exists()) {
            $this->loadDemoPeople();
            DB::transaction(fn () => $this->whatPeopleSay());
        }

        if (Thread::query()->withoutGlobalScopes()->where('title', self::REVIEWS_MARKER)->exists()) {
            return;
        }

        $this->loadDemoPeople();

        DB::transaction(function (): void {
            $this->enableReviewsEverywhere();
            $this->reviewsOfTheStack();
            $this->heldDeepReview();
            $this->addressInProgress();
            $this->finishedSecondRound();
            $this->quickReview();
            $this->pullRequestNoThreadHolds();
            $this->tuningAndOverrides();
        });
    }

    /**
     * A run on a database that already holds the story starts without the people the first run made.
     */
    private function loadDemoPeople(): void
    {
        $this->jane = User::query()->where('email', 'jane.cooper@example.com')->firstOrFail();
        $this->priya = User::query()->where('email', 'priya.shah@example.com')->firstOrFail();
        $this->sam = User::query()->where('email', 'sam.lee@example.com')->firstOrFail();
        $this->account = ClaudeAccount::query()->where('owner_user_id', $this->jane->id)->firstOrFail();
    }

    /**
     * The person `/letmein` signs in as. On a database that a visit made before the seed, that is not Jane, so this
     * person is made an admin (the tuning suggestions and Settings › PR review are for admins) and gives the ratings.
     */
    private function demoViewer(): User
    {
        $viewer = User::query()->orderBy('id')->firstOrFail();
        $viewer->forceFill(['is_admin' => true])->save();

        return $viewer;
    }

    private function enableReviewsEverywhere(): void
    {
        Repository::query()->firstOrCreate(['slug' => self::UNHELD_REPOSITORY], Repository::factory()->make(['slug' => self::UNHELD_REPOSITORY, 'name' => 'Payments API', 'github_full_name' => self::UNHELD_REPOSITORY, 'git_url' => 'https://github.com/acme/payments-api.git', 'ci_system' => 'github_actions'])->getAttributes());
        Repository::query()->where('slug', '!=', Repository::WORKSPACE_SLUG)->update(['pr_review_enabled' => true]);
    }

    /**
     * The four pull requests of "Add team invites", one review state each.
     */
    private function reviewsOfTheStack(): void
    {
        $this->setClock(50);
        $this->appPullRequestDeepRunning();
        $this->mobilePullRequestStoppedOnTheLimit();
        $this->websitePullRequestClean();
        $this->docsPullRequestStale();
    }

    /**
     * The careful one: a fast review is posted, the deep review runs, a teammate asked for changes, and the findings
     * sit in code with their proof, a proposed change and ratings.
     */
    private function appPullRequestDeepRunning(): void
    {
        $app = $this->stackChild('app');
        $this->headOfPullRequest($app, 128, self::APP_REVIEWED_SHA, ['pull_request_requested_reviewers' => ['sam-lee'], 'pull_request_opened_by_yak' => true]);
        $review = $this->postedReview('acme-app', 128, [
            'summary' => "The endpoint works for the happy path.\n\n- Validate the address before the invite goes out.\n- The route has no rate limit.", 'risk_assessment' => ['risk' => 'high'],
            'deep_review' => ['status' => 'running'],
            'pipeline' => ['decision' => ['ran' => true], 'deep' => ['prove' => ['candidates' => [['n' => 1, 'outcome' => 'reproduced'], ['n' => 2, 'outcome' => 'traced'], ['n' => 3, 'outcome' => null], ['n' => 4, 'outcome' => null], ['n' => 5, 'outcome' => null]]]]],
        ]);

        $validation = PrReviewCandidate::factory()->reproduced()->create([
            'pr_review_id' => $review->id, 'yak_task_id' => $review->yak_task_id, 'file_path' => 'app/Http/Controllers/InviteController.php', 'line_number' => 5, 'severity' => 'must_fix', 'category' => 'Correctness',
            'claim' => 'The invite goes out before the address is checked.', 'failure_scenario' => 'A typo in the address sends a mail to a stranger.',
            'evidence' => 'store() calls the mailer first and validates afterwards, so an invalid address is mailed before the request fails.',
            'proof_command' => 'vendor/bin/pest tests/Proof/InviteValidationTest.php', 'proof_output' => "FAIL  Tests\\Proof\\InviteValidationTest\n  x it does not mail an invalid address\n    Expected 0 mails sent, got 1.\n\nTests:  1 failed", 'proof_script_path' => 'tests/Proof/InviteValidationTest.php',
            'suggestion' => "```original\npublic function store(StoreInviteRequest \$request): Response {}\n```\n\n```suggestion\npublic function store(StoreInviteRequest \$request): Response\n{\n    \$data = \$request->validated();\n}\n```",
        ]);
        $throttle = PrReviewCandidate::factory()->create([
            'pr_review_id' => $review->id, 'yak_task_id' => $review->yak_task_id, 'file_path' => 'routes/web.php', 'line_number' => 42, 'severity' => 'must_fix', 'category' => 'Security', 'claim' => 'Anyone can send unlimited invites.',
            'failure_scenario' => 'A signed-in member sends thousands of invites a minute.', 'evidence' => 'The route group has no throttle middleware, and the controller does not count invites per team.',
            'suggestion' => "```original\nRoute::post('team/invites', [InviteController::class, 'store']);\n```\n\n```suggestion\nRoute::post('team/invites', [InviteController::class, 'store'])->middleware('throttle:20,1');\n```",
        ]);

        $first = $this->finding($review, 'must_fix', 'app/Http/Controllers/InviteController.php', 5, "**Validate first.** `store()` sends the invite before it checks the address.\n\n```suggestion\npublic function store(StoreInviteRequest \$request): Response\n```", ['proof_status' => 'reproduced', 'pr_review_candidate_id' => $validation->id, 'thumbs' => [2, 0]]);
        $second = $this->finding($review, 'must_fix', 'routes/web.php', 42, 'The invite route has no throttle: any member can send unlimited invites.', ['proof_status' => 'traced', 'pr_review_candidate_id' => $throttle->id, 'thumbs' => [1, 1]]);
        $third = $this->finding($review, 'should_fix', 'resources/js/team/InviteDialog.tsx', 1, 'The dialog stays enabled while the invite is sent; a double click sends two.', ['thumbs' => [0, 2]]);
        $fourth = $this->finding($review, 'consider', 'app/Http/Requests/StoreInviteRequest.php', 3, 'nit: add `authorize()` so the request says who may invite.', ['thumbs' => [0, 1]]);
        $this->finding($review, 'consider', 'tests/Feature/InviteTest.php', 2, 'Name the test after the behaviour, not the endpoint.');

        $viewer = $this->demoViewer();
        $this->rate($first, $viewer, 'up');
        $this->rate($first, $this->sam, 'up');
        $this->rate($second, $viewer, 'up');
        $this->rate($second, $this->priya, 'down', 'wrong_severity', 'The mobile app already throttles on its side.');
        $this->rate($third, $viewer, 'down', 'already_handled', 'The submit button disables on click in the next commit.');
        $this->rate($third, $this->sam, 'down', 'noise');
        $this->rate($fourth, $viewer, 'down', 'noise', 'We never use authorize().');

        PrTeammateReview::factory()->create(['pr_url' => $review->pr_url, 'repo' => 'acme-app', 'pr_number' => 128, 'author_login' => 'priya-shah', 'state' => 'changes_requested', 'body' => 'The route needs a policy check before this can merge.']);
        PrTeammateReviewThread::factory()->create(['pr_url' => $review->pr_url, 'repo' => 'acme-app', 'pr_number' => 128, 'author_login' => 'priya-shah', 'file_path' => 'routes/web.php', 'line_number' => 42, 'body' => 'Can we gate this on the team policy?', 'comments' => [['id' => 9001, 'author' => 'priya-shah', 'body' => 'Can we gate this on the team policy?', 'url' => null, 'createdAt' => now()->toIso8601String()]]]);
    }

    private function mobilePullRequestStoppedOnTheLimit(): void
    {
        $mobile = $this->stackChild('mobile');
        $this->headOfPullRequest($mobile, 41, sha1('mobile-head'));
        $this->reviewTask('acme-mobile', 41, ['status' => TaskStatus::Failed, 'failure_kind' => ReviewFailureKind::UsageLimit, 'resets_at' => $this->resetsAt(), 'stop_summary' => 'The review stopped on the usage limit of the account.']);
    }

    private function websitePullRequestClean(): void
    {
        $website = $this->stackChild('website');
        $this->headOfPullRequest($website, 77, sha1('website-head'));
        $this->postedReview('acme-website', 77, ['commit_sha_reviewed' => sha1('website-head'), 'verdict' => 'Approve', 'summary' => 'LGTM', 'risk_assessment' => ['risk' => 'low'], 'pipeline' => ['decision' => ['ran' => false]]]);
    }

    /**
     * Commits came after the review: the thread offers "View changes", read from a cached compare so no GitHub is needed.
     */
    private function docsPullRequestStale(): void
    {
        $docs = $this->stackChild('docs');
        $reviewed = sha1('docs-reviewed');
        $head = sha1('docs-head');
        $this->headOfPullRequest($docs, 19, $head);
        $review = $this->postedReview('acme-docs', 19, ['commit_sha_reviewed' => $reviewed, 'verdict' => 'Approve with suggestions', 'summary' => 'One suggestion for the new page.', 'risk_assessment' => ['risk' => 'low'], 'pipeline' => ['decision' => ['ran' => false]]]);
        $this->finding($review, 'should_fix', 'docs/teams/invites.md', 3, 'The page does not say who may send an invite.');

        RemoteRead::put("review-range:acme/docs:{$reviewed}:{$head}", [
            'from' => $reviewed, 'to' => $head,
            'commits' => [
                ['sha' => sha1('docs-1'), 'message' => 'Say who may send an invite', 'author' => 'yak-bot', 'at' => now()->subMinutes(30)->toIso8601String()],
                ['sha' => $head, 'message' => 'Link the invite page from the sidebar', 'author' => 'yak-bot', 'at' => now()->subMinutes(12)->toIso8601String()],
            ],
            'files' => [
                ['path' => 'docs/teams/invites.md', 'oldPath' => null, 'status' => 'modified', 'additions' => 2, 'deletions' => 1, 'patch' => "@@ -1,3 +1,4 @@\n # Invite a teammate\n \n-Open the team settings and choose Invite.\n+Only admins can invite. Open the team settings and choose Invite.\n+Invites expire after seven days.\n"],
                ['path' => 'docs/_sidebar.md', 'oldPath' => null, 'status' => 'modified', 'additions' => 1, 'deletions' => 0, 'patch' => "@@ -9,2 +9,3 @@\n * [Teams](teams/index.md)\n   * [Invites](teams/invites.md)\n+  * [Roles](teams/roles.md)\n"],
            ],
            'isTruncated' => false,
        ]);
    }

    /**
     * The deep review waits for the usage limit to reset.
     */
    private function heldDeepReview(): void
    {
        $thread = $this->reviewThread('acme-app', self::REVIEWS_MARKER, 131, 36, 'passing');
        $this->headOfPullRequest($thread, 131, self::APP_REVIEWED_SHA);
        $review = $this->postedReview('acme-app', 131, [
            'summary' => 'The limiter is correct; one question about the window.', 'risk_assessment' => ['risk' => 'high'],
            'deep_review' => ['status' => 'pending', 'held' => ['account' => 'Team account', 'percent' => 91, 'until' => $this->resetsAt()->toIso8601String()]], 'pipeline' => ['decision' => ['ran' => true]],
        ]);
        $this->finding($review, 'must_fix', 'app/Http/Middleware/ExportLimiter.php', 4, 'The limiter keys on the IP address, so a whole office shares one limit.', ['proof_status' => 'traced']);
        $this->finding($review, 'consider', 'app/Http/Middleware/ExportLimiter.php', 6, 'Read the limit from `config/limits.php`.');
        $this->diff($thread, [['app/Http/Middleware/ExportLimiter.php', DiffFileStatus::Added, 8, 0, $this->newFilePatch(['<?php', '', 'class ExportLimiter', '{', '    public function handle(): void {}', '', '    private int $perMinute = 60;', '}'])]]);
    }

    /**
     * The common case of the Review tab: the review found nine items, Yak handles seven on its own (one nit it leaves as
     * it is, with its reason) and asks two decisions, with what it found, why it matters and what each option would do.
     */
    private function addressInProgress(): void
    {
        $thread = $this->reviewThread('acme-app', 'Export usage as CSV', 134, 40, 'passing');
        $this->headOfPullRequest($thread, 134, self::APP_REVIEWED_SHA, ['pull_request_requested_reviewers' => ['sam-lee']]);
        $review = $this->postedReview('acme-app', 134, [
            'summary' => 'The export is correct for small teams. It needs the team scope, chunked writes and a cleanup.', 'risk_assessment' => ['risk' => 'high'],
            'deep_review' => ['status' => 'done'], 'pipeline' => ['decision' => ['ran' => true], 'deep' => ['finished_at' => now()->addMinutes(35)->toIso8601String()]],
        ]);
        $csv = 'app/Exports/UsageCsv.php';
        $controller = 'app/Http/Controllers/UsageExportController.php';

        $scopeProof = PrReviewCandidate::factory()->reproduced()->create([
            'pr_review_id' => $review->id, 'yak_task_id' => $review->yak_task_id, 'file_path' => $csv, 'line_number' => 42, 'severity' => 'must_fix', 'category' => 'Security',
            'claim' => "The export doesn't limit rows to the current team.", 'failure_scenario' => "A member of team 4 downloads team 12's usage.",
            'evidence' => 'rows() filters by the period only, so every team\'s rows land in the file.',
            'proof_command' => 'php artisan test --filter=export_only_includes_own_team', 'proof_output' => "FAIL  Tests\\Feature\\UsageExportTest\n  ✕ export only includes own team\n    Expected 3 rows, got 7.\n    Rows of team 12 appeared in team 4's file.", 'proof_script_path' => 'tests/Feature/UsageExportTest.php',
            'suggestion' => "```original\n        return UsageRecord::query()\n```\n\n```suggestion\n        return UsageRecord::query()\n            ->where('team_id', \$team->id)\n```",
        ]);
        $memoryTrace = PrReviewCandidate::factory()->create([
            'pr_review_id' => $review->id, 'yak_task_id' => $review->yak_task_id, 'file_path' => $csv, 'line_number' => 58, 'severity' => 'should_fix', 'category' => 'Performance', 'claim' => 'Every row is loaded into memory at once.',
            'failure_scenario' => "A large team's export runs out of memory.", 'evidence' => 'The download calls the writer with the whole period; get() loads every matching row before writing any; memory is capped at 256 MB and 400,000 rows need about 310 MB.',
            'suggestion' => "```original\n        foreach (\$this->rows(\$team, \$period)->get() as \$record) {\n```\n\n```suggestion\n        \$this->rows(\$team, \$period)->chunk(1000, function (\$records) use (\$file) {\n            foreach (\$records as \$record) {\n```",
        ]);

        $scope = $this->finding($review, 'must_fix', $csv, 42, "The export doesn't limit rows to the current team, so any member can download another team's usage.", ['category' => 'Security', 'proof_status' => 'reproduced', 'pr_review_candidate_id' => $scopeProof->id]);
        $memory = $this->finding($review, 'should_fix', $csv, 58, "Every row is loaded into memory at once, so a large team's export will run out of memory.", ['category' => 'Performance', 'proof_status' => 'traced', 'pr_review_candidate_id' => $memoryTrace->id]);
        $name = $this->finding($review, 'should_fix', $csv, 20, 'Should the file be named after the team, or after the team and the date range?', ['is_question' => true, 'category' => 'Product choice']);
        $volume = $this->finding($review, 'should_fix', $controller, 24, 'Does any team have more than a million usage rows a month? Above that, a download can time out.', ['is_question' => true, 'source' => PrReviewFinding::SOURCE_DEEP, 'category' => 'Production fact']);
        $naming = $this->finding($review, 'consider', $csv, 33, '`$rows` holds a query, not rows; `$query` would read better.', ['category' => 'Naming']);
        $timezone = $this->finding($review, 'should_fix', $csv, 71, "Dates are written in the server's time zone instead of the team's.", ['category' => 'Correctness', 'resolution_status' => 'withdrawn']);
        $cleanup = $this->finding($review, 'should_fix', $csv, 47, 'If writing fails halfway, the temporary file is never deleted and fills the disk over time.', ['category' => 'Reliability']);
        $this->rate($scope, $this->demoViewer(), 'up');

        $priya = PrTeammateReviewThread::factory()->create(['pr_url' => $review->pr_url, 'repo' => 'acme-app', 'pr_number' => 134, 'author_login' => 'priya-shah', 'file_path' => $csv, 'line_number' => 50, 'body' => 'Please add a header row. Finance imports these into Sheets and the columns need names.']);
        $sam = PrTeammateReviewThread::factory()->create(['pr_url' => $review->pr_url, 'repo' => 'acme-app', 'pr_number' => 134, 'author_login' => 'sam-lee', 'file_path' => 'resources/js/pages/Usage/Index.tsx', 'line_number' => 88, 'body' => 'Could the button say “Download CSV”? “Export” sounds like it emails something.']);
        PrTeammateReview::factory()->create(['pr_url' => $review->pr_url, 'repo' => 'acme-app', 'pr_number' => 134, 'author_login' => 'priya-shah', 'state' => 'changes_requested', 'body' => '']);
        $this->diff($thread, [
            [$csv, DiffFileStatus::Added, 74, 0, $this->newFilePatch($this->usageCsvLines())],
            [$controller, DiffFileStatus::Added, 30, 0, $this->newFilePatch($this->usageControllerLines())],
        ]);

        $run = TaskRun::factory()->create(['thread_id' => $thread->id, 'yak_task_id' => $thread->pullRequestTask()?->id, 'turn_state' => TurnState::Running, 'started_at' => $this->start->addMinutes(self::HISTORY_MINUTES - 3)]);
        ThreadTurnMessage::query()->create(['task_run_id' => $run->id, 'uuid' => (string) Str::uuid(), 'kind' => TurnMessageKind::Prompt, 'state' => 'sent', 'text' => 'Address the review feedback on #134', 'intent' => ReviewAddressFlow::INTENT_ADDRESS, 'author_user_id' => $this->jane->id, 'author_name' => $this->jane->name]);
        $this->publisher()->append($thread->id, 'turn', ['turnId' => $run->id, 'state' => 'running']);

        $item = fn (string $key, array $attributes): ReviewAddressItem => ReviewAddressItem::factory()->create(['thread_id' => $thread->id, 'task_run_id' => $run->id, 'repo' => 'acme-app', 'pr_number' => 134, 'pr_url' => $review->pr_url, 'item_key' => $key, ...$attributes]);
        $fromFinding = fn (PrReviewFinding $finding, string $summary, array $attributes): ReviewAddressItem => $item("finding:{$finding->id}", ['severity' => $finding->severity, 'is_question' => $finding->is_question, 'source' => $finding->source === PrReviewFinding::SOURCE_DEEP ? 'deep' : 'yak', 'file_path' => $finding->file_path, 'line_number' => $finding->line_number, 'summary' => $summary, ...$attributes]);
        $fromFinding($scope, 'Scope the usage export to the current team.', ['status' => 'fixed', 'sha' => sha1('scope-export'), 'why' => 'Added the team filter and a test that fails without it.']);
        $fromFinding($memory, 'Write the export in chunks of 1,000 rows.', ['status' => 'fixing']);
        $fromFinding($cleanup, 'Delete the temporary file after sending it.', ['status' => 'queued']);
        $fromFinding($naming, 'Rename `$rows` to `$query`.', ['status' => 'skipped', 'why' => 'Left as is: the other three exports use the same name, and changing one would make them inconsistent.']);
        $fromFinding($timezone, 'Write dates in the team\'s time zone.', ['status' => 'withdrawn', 'why' => '`toCsv()` converts the date to the team\'s time zone before this line runs, so the file is already correct.']);
        $fromFinding($name, 'Name the file after the team or the date range?', ['status' => 'asking']);
        $fromFinding($volume, 'Does any team export more than a million rows a month?', ['status' => 'asking']);
        $item("thread:{$priya->id}", ['kind' => ReviewAddressItem::KIND_TEAMMATE_THREAD, 'source' => 'teammate', 'author_login' => 'priya-shah', 'severity' => null, 'file_path' => $csv, 'line_number' => 50, 'summary' => 'Please add a header row. Finance imports these into Sheets and the columns need names.', 'status' => 'fixed', 'sha' => sha1('header-row'), 'reply_body' => 'Added in ' . substr(sha1('header-row'), 0, 7) . ': the first row is Date, Units, Feature, User.', 'reply_status' => 'ready']);
        $item("thread:{$sam->id}", ['kind' => ReviewAddressItem::KIND_TEAMMATE_THREAD, 'source' => 'teammate', 'author_login' => 'sam-lee', 'severity' => null, 'file_path' => 'resources/js/pages/Usage/Index.tsx', 'line_number' => 88, 'summary' => 'Could the button say “Download CSV”? “Export” sounds like it emails something.', 'status' => 'fixing']);

        ReviewQuestionCard::factory()->create(['thread_id' => $thread->id, 'task_run_id' => $run->id, 'version' => 1, 'steps' => [
            $this->questionStep('s1', 'File name', 'What should the downloaded file be called?', [
                ['label' => 'Team and date range', 'example' => 'acme-usage-2026-11.csv', 'description' => 'Each month gets its own file and sorts in order. Names get a little longer.', 'recommended' => true],
                ['label' => 'Team only', 'example' => 'acme-usage.csv', 'description' => 'Shorter, but monthly downloads still collide in the Downloads folder.', 'recommended' => false],
            ], [
                'found' => 'Every export downloads as usage.csv, whatever the team or the month.',
                'why' => 'Finance downloads one file a month. With identical names the files overwrite each other or pile up as “usage (2).csv”, and it gets easy to send the wrong month.',
                'recommendation' => 'It is the only option that keeps months apart, and it is a one-line change.',
                'findingId' => $name->id, 'itemKey' => "finding:{$name->id}",
            ]),
            $this->questionStep('s2', 'Volume', 'Does any team export more than a million rows a month?', [
                ['label' => 'No, keep it a download', 'description' => 'Stays a direct download. Nothing more to build; this pull request is complete.', 'recommended' => true],
                ['label' => 'Yes, queue it and email a link', 'description' => 'Becomes a background job that emails a link: a queued job, an email and file storage, about a day of work. Yak would start a separate thread so this pull request can still merge.', 'recommended' => false],
            ], [
                'found' => 'The export builds the whole file while the person waits, then starts the download.',
                'why' => 'Above about a million rows, building the file takes longer than the 60-second request limit and the download fails without a message. Yak can\'t see production data, so it can\'t tell whether any team is that big.',
                'recommendation' => 'The biggest team in the test data has 400,000 rows a month. Pick “Yes” only if you know a team that is more than twice as big.',
                'findingId' => $volume->id, 'itemKey' => "finding:{$volume->id}",
            ]),
        ]]);
    }

    /**
     * @return list<string>
     */
    private function usageCsvLines(): array
    {
        $lines = array_fill(0, 74, '');
        foreach ([
            1 => '<?php', 3 => 'namespace App\\Exports;', 5 => 'use App\\Models\\Team;', 6 => 'use App\\Models\\UsageRecord;', 8 => 'final class UsageCsv', 9 => '{',
            18 => '    public function filename(Team $team, Period $period): string', 19 => '    {', 20 => "        return 'usage.csv';", 21 => '    }',
            31 => '    public function build(Team $team, Period $period, SplFileObject $file): void', 32 => '    {', 33 => '        $rows = $this->rows($team, $period);', 34 => '        $this->write($file, $rows);', 35 => '    }',
            39 => '    private function rows(Team $team, Period $period)', 40 => '    {', 41 => '        return UsageRecord::query()', 42 => "            ->whereBetween('recorded_at', [\$period->start, \$period->end])", 43 => "            ->orderBy('recorded_at');", 44 => '    }',
            46 => '    public function open(): SplFileObject', 47 => "        \$path = tempnam(sys_get_temp_dir(), 'usage');", 48 => "        return new SplFileObject(\$path, 'w');", 50 => '        $this->write($file, $team, $period);',
            56 => '    public function write(SplFileObject $file, Team $team, Period $period): void', 57 => '    {', 58 => '        foreach ($this->rows($team, $period)->get() as $record) {', 59 => '            $file->fputcsv($record->toCsv());', 60 => '        }', 61 => '    }',
            70 => '        return [', 71 => "            \$record->recorded_at->format('Y-m-d H:i'),", 72 => '            $record->units,', 73 => '        ];', 74 => '}',
        ] as $number => $text) {
            $lines[$number - 1] = $text;
        }

        return $lines;
    }

    /**
     * @return list<string>
     */
    private function usageControllerLines(): array
    {
        $lines = array_fill(0, 30, '');
        foreach ([1 => '<?php', 3 => 'final class UsageExportController', 4 => '{', 18 => '    public function __invoke(Team $team, Period $period, UsageCsv $csv)', 19 => '    {', 20 => '        $file = $csv->open();', 21 => '        $csv->write($file, $team, $period);', 23 => '        return response()->download(', 24 => '            $file->getPathname(), $csv->filename($team, $period)', 25 => '        );', 26 => '    }', 30 => '}'] as $number => $text) {
            $lines[$number - 1] = $text;
        }

        return $lines;
    }

    /**
     * Round 1 asked for changes, an address turn fixed them, round 2 is clean and the teammate approved.
     */
    private function finishedSecondRound(): void
    {
        $thread = $this->reviewThread('acme-website', 'Cache the pricing page', 80, 42, 'passing');
        $head = sha1('pricing-round-2');
        $this->headOfPullRequest($thread, 80, $head, ['pull_request_reviews' => ['priya-shah' => ['state' => 'approved']]]);
        $first = $this->postedReview('acme-website', 80, ['commit_sha_reviewed' => sha1('pricing-round-1'), 'summary' => 'Two things to fix before this is safe to cache.', 'risk_assessment' => ['risk' => 'high'], 'created_at' => now()->subHours(2), 'submitted_at' => now()->subHours(2)]);
        $second = $this->postedReview('acme-website', 80, ['commit_sha_reviewed' => $head, 'review_scope' => 'incremental', 'incremental_base_sha' => sha1('pricing-round-1'), 'verdict' => 'Approve', 'summary' => 'Both fixes check out.', 'risk_assessment' => ['risk' => 'low'], 'pipeline' => ['decision' => ['ran' => false]]]);
        $stale = $this->finding($first, 'must_fix', 'resources/views/pricing.blade.php', 20, 'The cached page shows one team\'s plan to the next visitor.', ['proof_status' => 'traced', 'resolution_status' => 'fixed']);
        $key = $this->finding($first, 'should_fix', 'app/Http/Controllers/PricingController.php', 9, 'The cache key ignores the currency.', ['resolution_status' => 'fixed']);
        $ttl = $this->finding($first, 'consider', 'config/cache.php', 14, 'A one-day time to live is long for prices.', ['resolution_status' => 'withdrawn']);
        PrTeammateReview::factory()->create(['pr_url' => $first->pr_url, 'repo' => 'acme-website', 'pr_number' => 80, 'author_login' => 'priya-shah', 'state' => 'changes_requested', 'submitted_at' => now()->subHours(2)]);
        PrTeammateReview::factory()->create(['pr_url' => $first->pr_url, 'repo' => 'acme-website', 'pr_number' => 80, 'author_login' => 'priya-shah', 'state' => 'approved', 'submitted_at' => now()->subMinutes(5)]);

        $run = TaskRun::factory()->create(['thread_id' => $thread->id, 'yak_task_id' => $thread->pullRequestTask()?->id, 'turn_state' => TurnState::Completed, 'started_at' => now()->subHours(2), 'finished_at' => now()->subMinutes(70)]);
        ThreadTurnMessage::query()->create(['task_run_id' => $run->id, 'uuid' => (string) Str::uuid(), 'kind' => TurnMessageKind::Prompt, 'state' => 'sent', 'text' => 'Address the review feedback on #80', 'intent' => ReviewAddressFlow::INTENT_ADDRESS, 'author_user_id' => $this->jane->id, 'author_name' => $this->jane->name]);
        $this->publisher()->append($thread->id, 'turn', ['turnId' => $run->id, 'state' => 'running']);
        $this->publisher()->append($thread->id, 'turn', ['turnId' => $run->id, 'state' => 'completed']);

        foreach ([[$stale, 'fixed', 'Key the cached page by team.'], [$key, 'fixed', 'Add the currency to the cache key.'], [$ttl, 'wont_fix', 'Prices change once a quarter.']] as [$finding, $status, $summary]) {
            ReviewAddressItem::factory()->create(['thread_id' => $thread->id, 'task_run_id' => $run->id, 'repo' => 'acme-website', 'pr_number' => 80, 'pr_url' => $first->pr_url, 'item_key' => "finding:{$finding->id}", 'severity' => $finding->severity, 'file_path' => $finding->file_path, 'line_number' => $finding->line_number, 'summary' => $summary, 'status' => $status, 'sha' => $status === 'fixed' ? sha1("fix-{$finding->id}") : null, 'created_at' => now()->subMinutes(75), 'updated_at' => now()->subMinutes(75)]);

            // Round 2 confirmed the fixes and resolved their threads.
            if ($status === 'fixed') {
                PrReviewComment::query()->whereKey($finding->pr_review_comment_id)->update(['resolved_in_review_id' => $second->id]);
            }
        }

        ReviewAddressRound::factory()->create(['thread_id' => $thread->id, 'task_run_id' => $run->id, 'repo' => 'acme-website', 'pr_number' => 80, 'pr_url' => $first->pr_url, 'tier' => 'careful', 'state' => 'requested', 'sha' => $head, 'tests_passed' => true, 'fixed_count' => 2, 'skipped_count' => 1, 'teammates' => ['priya-shah'], 'rerequested_at' => now()->subMinutes(60), 'created_at' => now()->subMinutes(70)]);
        $this->diff($thread, [['resources/views/pricing.blade.php', DiffFileStatus::Modified, 4, 1, "@@ -18,2 +18,5 @@\n <h2>Plans</h2>\n-@include('pricing.plans')\n+@cache(\"pricing.{\$team->id}.{\$currency}\")\n+@include('pricing.plans')\n+@endcache\n"]]);
    }

    /**
     * A low-risk pull request: Yak's quick card with its findings to tick and Apply.
     */
    private function quickReview(): void
    {
        $thread = $this->reviewThread('acme-docs', 'Fix typos in the importer docs', 23, 44, 'passing');
        $this->headOfPullRequest($thread, 23, sha1('typos-head'));
        $review = $this->postedReview('acme-docs', 23, ['commit_sha_reviewed' => sha1('typos-head'), 'verdict' => 'Approve with suggestions', 'summary' => 'Three small things.', 'risk_assessment' => ['risk' => 'low'], 'pipeline' => ['decision' => ['ran' => false]]]);
        $this->finding($review, 'should_fix', 'docs/importer/columns.md', 2, "The column table says `colum`.\n\n```suggestion\nMap each column to a field.\n```", ['placement' => PrReviewFinding::PLACEMENT_INLINE]);
        $this->finding($review, 'consider', 'docs/importer/columns.md', 4, 'nit: end the sentence with a full stop.');
        $this->finding($review, 'consider', 'docs/importer/index.md', 3, 'nit: link the column page.');
        $this->diff($thread, [['docs/importer/columns.md', DiffFileStatus::Modified, 3, 3, $this->newFilePatch(['# Columns', 'Map each colum to a field', '', 'Unmapped columns are skipped'])], ['docs/importer/index.md', DiffFileStatus::Modified, 1, 1, $this->newFilePatch(['# Importer', 'Start here', 'Then read columns'])]]);
    }

    /**
     * The Review tab before and after a review: one queued, one running, one skipped as a fork, and one merged.
     */
    private function reviewsBeforeAndAfter(): void
    {
        $queued = $this->reviewThread('acme-app', 'Show the plan name in the invoice header', 140, 45, 'passing');
        $this->headOfPullRequest($queued, 140, sha1('queued-head'));
        $this->reviewTask('acme-app', 140, ['status' => TaskStatus::Pending, 'started_at' => null, 'completed_at' => null]);

        $running = $this->reviewThread('acme-app', 'Paginate the audit log', 141, 46, 'passing');
        $this->headOfPullRequest($running, 141, sha1('running-head'));
        $this->reviewTask('acme-app', 141, ['status' => TaskStatus::Running, 'started_at' => now()->subMinutes(2), 'completed_at' => null]);

        $fork = $this->reviewThread('acme-app', 'Translate the settings page', 142, 47, 'passing');
        $this->headOfPullRequest($fork, 142, sha1('fork-head'));
        PrReviewSkip::query()->create(['pr_url' => $this->prUrl('acme-app', 142), 'repo' => 'acme-app', 'pr_number' => 142, 'head_sha' => sha1('fork-head'), 'code' => 'fork', 'reason' => 'From a fork', 'skipped_at' => now()]);

        $merged = $this->reviewThread('acme-app', 'Cache the pricing table', 143, 48, 'passing');
        $this->headOfPullRequest($merged, 143, sha1('merged-head'), ['pull_request_state' => 'merged', 'pull_request_closed_at' => now()]);
        $review = $this->postedReview('acme-app', 143, ['commit_sha_reviewed' => sha1('merged-head'), 'verdict' => 'Approve with suggestions', 'summary' => 'One suggestion.', 'risk_assessment' => ['risk' => 'low'], 'pipeline' => ['decision' => ['ran' => false]]]);
        $this->finding($review, 'should_fix', 'app/Billing/PricingTable.php', 12, 'Forget the cached table when a price changes.', ['resolution_status' => 'fixed']);
    }

    /**
     * The Feedback tab in every situation, one thread for each.
     */
    private function whatPeopleSay(): void
    {
        Repository::query()->where('slug', 'acme-app')->update(['pr_review_enabled' => true]);

        foreach (array_keys(FeedbackSituations::TITLES) as $index => $situation) {
            $number = 160 + $index;
            $thread = $this->reviewThread('acme-app', FeedbackSituations::TITLES[$situation], $number, 48, 'passing');
            $this->headOfPullRequest($thread, $number, sha1("feedback-{$situation}"));
            (new FeedbackSituations(ThreadRepository::query()->where('thread_id', $thread->id)->where('pull_request_number', $number)->firstOrFail()))->build($situation);
        }
    }

    /**
     * Yak reviewed this pull request, but no thread holds it: its review page offers to start one that takes it over.
     */
    private function pullRequestNoThreadHolds(): void
    {
        $this->setClock(52);
        $review = $this->postedReview(self::UNHELD_REPOSITORY, 301, ['summary' => 'The refund path double-charges on retry.', 'risk_assessment' => ['risk' => 'high'], 'taskAttributes' => ['branch_name' => 'refund-retry-fix', 'description' => 'Review PR #301: Retry refunds safely']]);
        $this->finding($review, 'must_fix', 'app/Refunds/RefundRetry.php', 27, 'A retry after a timeout charges the customer a second time.', ['proof_status' => 'traced']);
        $this->finding($review, 'should_fix', 'tests/Refunds/RefundRetryTest.php', 8, 'The test never retries, so it cannot fail.');
    }

    private function tuningAndOverrides(): void
    {
        ReviewTuningSuggestion::factory()->create(['title' => 'Raise the large change threshold', 'why' => 'Four large changes got a deep review that found nothing (finding:1, finding:2).', 'change' => ['values' => ['large_change_lines' => 1500]], 'evidence' => ['finding:1', 'finding:2']]);
        ReviewTuningSuggestion::factory()->prompt()->create(['why' => 'Eleven 👎 on style nits in three weeks, most of them "Noise / nitpick".', 'evidence' => ['finding:3', 'finding:4']]);
        ReviewTuningSuggestion::factory()->pathExcludes('acme-docs')->create(['why' => 'Findings on generated reference pages were rated "Wrong" five times.', 'evidence' => ['finding:5']]);
        ReviewTuningSuggestion::factory()->applied($this->jane->id, now()->subDays(10))->create([
            'title' => 'Skip the planner for docs-only changes', 'why' => 'Docs-only pull requests got a deep review that found nothing.', 'change' => ['values' => ['risk_trigger' => false]], 'evidence' => ['finding:6'],
            'baseline' => ['downRate' => 41.2, 'votes' => 17, 'misses' => 3],
        ]);

        app(DeepReviewSettings::class)->storeRepository($this->repositoryBySlug('acme-app'), ['large_change_lines' => 600, 'specialists' => ['performance' => ['enabled' => false]]]);
    }

    private function repositoryBySlug(string $slug): Repository
    {
        return Repository::query()->where('slug', $slug)->firstOrFail();
    }

    private function stackChild(string $key): Thread
    {
        return $this->children[$key] ?? Thread::query()->withoutGlobalScopes()->where('name', $key)->whereNotNull('parent_thread_id')->firstOrFail();
    }

    /**
     * A thread of Jane's that opened a pull request, with its one turn and the answer.
     */
    private function reviewThread(string $repo, string $title, int $number, int $minute, string $checks): Thread
    {
        $this->setClock($minute);
        [$thread, $task] = $this->thread($title, $repo, ['source' => ThreadSource::Dashboard, 'last_activity_at' => $this->start->addMinutes($minute + 4), 'opens_pull_request' => true], "Work on: {$title}", $this->jane);
        $this->answered($thread, $task, $minute, $minute + 4, $this->jane);
        $this->pullRequest($thread, $number, 3, 40, 6, $minute + 4, $checks, $minute + 6);
        $this->say($thread, $this->assistant("The change is ready and the pull request #{$number} is open for review."));

        return $thread;
    }

    /**
     * Sets the head of the pull request a thread holds, and the person who opened it.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function headOfPullRequest(Thread $thread, int $number, string $head, array $attributes = []): void
    {
        $row = ThreadRepository::query()->where('thread_id', $thread->id)->where('pull_request_number', $number)->firstOrFail();
        $row->forceFill(['pull_request_head_sha' => $head, 'pull_request_author_login' => 'jane-cooper', 'pull_request_opened_by_yak' => true, ...$attributes])->save();
    }

    /**
     * A finished review task and the review it posted.
     *
     * @param  array<string, mixed>  $attributes  `taskAttributes` goes to the review task
     */
    private function postedReview(string $slug, int $number, array $attributes = []): PrReview
    {
        $taskAttributes = $attributes['taskAttributes'] ?? [];
        unset($attributes['taskAttributes']);
        $task = $this->reviewTask($slug, $number, $taskAttributes);

        return PrReview::factory()->create([
            'yak_task_id' => $task->id, 'repo' => $slug, 'pr_number' => $number, 'pr_url' => $this->prUrl($slug, $number), 'github_review_id' => 4400 + $number, 'commit_sha_reviewed' => self::APP_REVIEWED_SHA,
            'verdict' => 'Request changes', 'summary' => 'Two things to fix.', 'submitted_at' => now(), 'risk_assessment' => ['risk' => 'high'], 'pipeline' => ['decision' => ['ran' => true, 'reasons' => ['The fast review found a must-fix outside the excluded paths.']]], ...$attributes,
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function reviewTask(string $slug, int $number, array $attributes = []): YakTask
    {
        return YakTask::factory()->create(['mode' => TaskMode::Review, 'status' => TaskStatus::Success, 'repo' => $slug, 'pr_url' => $this->prUrl($slug, $number), 'started_at' => now()->subMinutes(8), 'completed_at' => now()->subMinutes(2), ...$attributes]);
    }

    /**
     * A finding with the GitHub comment it was posted as. `thumbs` is `[up, down]` on that comment.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function finding(PrReview $review, string $severity, string $file, int $line, string $body, array $attributes = []): PrReviewFinding
    {
        [$up, $down] = $attributes['thumbs'] ?? [0, 0];
        unset($attributes['thumbs']);
        $category = $severity === 'must_fix' ? 'Correctness' : 'Conventions';
        $comment = PrReviewComment::factory()->create(['pr_review_id' => $review->id, 'file_path' => $file, 'line_number' => $line, 'severity' => $severity, 'category' => $category, 'body' => $body, 'thumbs_up' => $up, 'thumbs_down' => $down]);

        return PrReviewFinding::factory()->create([
            'pr_review_id' => $review->id, 'pr_review_comment_id' => $comment->id, 'repo' => $review->repo, 'pr_number' => $review->pr_number, 'pr_url' => $review->pr_url, 'review_scope' => $review->review_scope,
            'severity' => $severity, 'file_path' => $file, 'line_number' => $line, 'body' => $body, 'category' => $category, 'placement' => PrReviewFinding::PLACEMENT_INLINE, ...$attributes,
        ]);
    }

    private function rate(PrReviewFinding $finding, User $person, string $value, ?string $reason = null, ?string $note = null): void
    {
        PrReviewRating::factory()->create(['pr_review_finding_id' => $finding->id, 'user_id' => $person->id, 'github_login' => $person->github_login, 'value' => $value, 'reason' => $reason, 'note' => $note]);
    }

    /**
     * @param  list<array{label: string, recommended: bool}>  $options
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function questionStep(string $id, string $header, string $question, array $options, array $attributes = []): array
    {
        return [
            'id' => $id, 'pr' => 134, 'header' => $header, 'question' => $question, 'why' => null, 'findingId' => null, 'itemKey' => null, 'multiSelect' => false,
            'options' => array_map(fn (array $option): array => ['description' => '', ...$option], $options), 'addedInVersion' => 1, 'removedReason' => null, 'answer' => null, ...$attributes,
        ];
    }

    /**
     * @param  list<string>  $lines
     */
    private function newFilePatch(array $lines): string
    {
        return '@@ -0,0 +1,' . count($lines) . " @@\n+" . implode("\n+", $lines) . "\n";
    }

    private function prUrl(string $slug, int $number): string
    {
        return 'https://github.com/' . $this->repositoryBySlug($slug)->github_full_name . "/pull/{$number}";
    }

    /**
     * An hour after the seed, so a held review and a stopped one read as "resets in about an hour".
     */
    private function resetsAt(): CarbonImmutable
    {
        return $this->start->addMinutes(self::HISTORY_MINUTES + 60);
    }
}
