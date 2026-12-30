<?php

use App\Channels\GitHub\AppService;
use App\Channels\Linear\LinearIssueClient;
use App\Models\Artifact;
use App\Models\PrReview;
use App\Models\PrReviewFinding;
use App\Models\Repository;
use App\Models\ReviewCaseSet;
use App\Models\ReviewCopy;
use App\Models\User;
use App\Models\VideoMetric;
use App\Models\YakTask;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Support\FakeReviewGitHub;
use Tests\Support\SavedPage;

/*
 * The review page of one pull request, saved for the page tests in tests/Pages/review-page: a teammate's, with a finding of
 * Yak, a Linear issue and a video, the same one with a running copy of the app, and the person's own. UPDATE_PAGE_FIXTURES=1 saves them again.
 */
const PLANTS_HEAD = 'c3f0a1b2c3d4e5f60718293a4b5c6d7e8f901234';
const PLANTS_SECOND = 'b2e0a1b2c3d4e5f60718293a4b5c6d7e8f901234';
const PLANTS_FIRST = 'a1d0a1b2c3d4e5f60718293a4b5c6d7e8f901234';

/** @return list<array<string, mixed>> */
function plantFiles(): array
{
    $added = fn (string $code): string => '@@ -0,0 +1,' . (substr_count($code, "\n") + 1) . " @@\n+" . str_replace("\n", "\n+", $code);
    $file = fn (string $path, string $status, int $additions, int $deletions, string $patch): array => ['path' => $path, 'oldPath' => null, 'status' => $status, 'additions' => $additions, 'deletions' => $deletions, 'patch' => $patch];

    return [
        $file('app/Console/Commands/SendWateringRemindersCommand.php', 'added', 20, 0, $added("<?php\n\nnamespace App\\Console\\Commands;\n\nuse App\\Models\\Plant;\nuse App\\Services\\WateringSchedule;\nuse Illuminate\\Console\\Command;\n\nclass SendWateringRemindersCommand extends Command\n{\n    protected \$signature = 'plants:send-reminders {--dry-run : List them without sending}';\n\n    public function handle(WateringSchedule \$schedule): int\n    {\n        foreach (Plant::query()->with('owner')->lazy() as \$plant) {\n            \$this->line(\"{\$plant->owner->name}: {\$plant->name}\");\n        }\n\n        return self::SUCCESS;\n    }")),
        $file('app/Models/Plant.php', 'modified', 1, 0, "@@ -21,6 +21,7 @@ class Plant extends Model\n     protected function casts(): array\n     {\n         return [\n+            'reminders_enabled' => 'boolean',\n             'watered_at' => 'immutable_datetime',\n         ];\n     }"),
        $file('app/Services/WateringSchedule.php', 'added', 19, 0, $added("<?php\n\nnamespace App\\Services;\n\nuse App\\Models\\Plant;\nuse Carbon\\CarbonImmutable;\n\nclass WateringSchedule\n{\n    public function nextWatering(Plant \$plant): CarbonImmutable\n    {\n        return \$plant->watered_at->addDays(\$plant->water_every_days);\n    }\n\n    public function isDueTomorrow(Plant \$plant): bool\n    {\n        return \$this->nextWatering(\$plant)->isSameDay(now()->addDay());\n    }\n}")),
        $file('database/migrations/2026_01_20_100000_add_reminders_enabled_to_plants.php', 'added', 3, 0, $added("Schema::table('plants', function (Blueprint \$table): void {\n    \$table->boolean('reminders_enabled')->default(false);\n});")),
        $file('docs/reminders.md', 'modified', 2, 0, "@@ -1 +1,3 @@\n # Plants\n+\n+People get a reminder at 18:00 on the day before a plant needs water."),
        $file('public/images/plant.png', 'modified', 0, 0, ''),
        $file('resources/js/pages/Plants/Show.tsx', 'modified', 6, 1, "@@ -34,3 +34,8 @@ export default function Show\n             <Heading>{plant.name}</Heading>\n-            <p>Water every {plant.waterEveryDays} days</p>\n+            <NextWatering plant={plant} />\n+            <Toggle\n+                label=\"Remind me the evening before\"\n+                checked={plant.remindersEnabled}\n+                onChange={saveReminders}\n+            />\n         </Page>"),
        $file('tests/Feature/SendWateringRemindersTest.php', 'added', 8, 0, $added("it('reminds the owner the evening before', function (): void {\n    Notification::fake();\n    \$plant = Plant::factory()->dueTomorrow()->create();\n\n    \$this->artisan('plants:send-reminders')->assertSuccessful();\n\n    Notification::assertSentTo(\$plant->owner, PlantNeedsWater::class);\n});")),
    ];
}

/** GitHub's REST side: the files of the pull request, what changed between two commits, the tree and one file. */
function plantsOnGitHub(): void
{
    $files = array_map(fn (array $file): array => [...$file, 'patch' => $file['patch'] === '' ? null : $file['patch']], plantFiles());
    $github = test()->mock(AppService::class);
    $github->shouldReceive('listPullRequestFilesOrFail')->andReturn(array_map(fn (array $file): array => ['filename' => $file['path'], 'status' => $file['status'], 'additions' => $file['additions'], 'deletions' => $file['deletions'], ...($file['patch'] === null ? [] : ['patch' => $file['patch']])], $files));
    $github->shouldReceive('getPullRequestOrFail')->andReturn(['head' => ['sha' => PLANTS_HEAD], 'base' => ['ref' => 'main']]);
    $github->shouldReceive('isAncestor')->andReturn(true);
    $github->shouldReceive('compareForReview')->andReturn(['commits' => [], 'files' => [
        ['path' => 'app/Services/WateringSchedule.php', 'oldPath' => null, 'status' => 'modified', 'additions' => 1, 'deletions' => 1, 'patch' => "@@ -14,6 +14,6 @@ class WateringSchedule\n \n     public function isDueTomorrow(Plant \$plant): bool\n     {\n-        return \$this->nextWatering(\$plant)->isTomorrow();\n+        return \$this->nextWatering(\$plant)->isSameDay(now()->addDay());\n     }\n }"],
    ], 'isTruncated' => false]);
    $github->shouldReceive('listTreePaths')->andReturn(['README.md', 'app/Models/Owner.php', ...array_column($files, 'path')]);
    $github->shouldReceive('getFileContents')->andReturn(implode("\n", array_map(fn (int $line): string => "// line {$line}", range(1, 60))) . "\n");
    $github->shouldReceive('installationClient')->andReturnUsing(fn () => Http::withToken('token'));
    Http::fake(['api.github.com/repos/acme/plants-web/commits*' => Http::response([...array_fill(0, 43, ['author' => ['login' => 'noor-sand']]), ...array_fill(0, 12, ['author' => ['login' => 'ida-berg']])])]);
}

/** @return list<string> */
function reviewPageAnswers(string $url): array
{
    return [
        "{$url}/files" => "{$url}/files?head=" . PLANTS_HEAD . '&base=main',
        "{$url}/range" => "{$url}/files?head=" . PLANTS_HEAD . '&base=main&from=' . PLANTS_FIRST,
        "{$url}/tree" => "{$url}/tree?head=" . PLANTS_HEAD,
        "{$url}/content" => "{$url}/content?head=" . PLANTS_HEAD . '&path=app/Models/Plant.php',
        "{$url}/questions" => "{$url}/questions",
    ];
}

/**
 * The page as it is without a running copy of the app: for a repository that Yak does not work on. Only the page itself is
 * read that way, because the files behind it need an active one.
 */
function pageWithoutCopy(string $url): TestResponse
{
    $repository = Repository::query()->where('slug', 'acme/plants-web')->sole();
    $repository->update(['is_active' => false]);
    $page = test()->get($url);
    $repository->update(['is_active' => true]);

    return $page;
}

beforeEach(function (): void {
    SavedPage::start();
    config(['yak.channels.github.installation_id' => 1]);
    $this->jane = User::factory()->withGitHub(4242, 'jane-cooper')->create(['name' => 'Jane Cooper', 'email' => 'jane@example.com', 'github_access_token' => 'gho_jane']);
    User::factory()->withGitHub(4243, 'noor-sand')->create(['name' => 'Noor Sand', 'email' => 'noor@example.com']);
    User::factory()->withGitHub(4244, 'ida-berg')->create(['name' => 'Ida Berg', 'email' => 'ida@example.com']);
    Repository::factory()->create(['slug' => 'acme/plants-web', 'name' => 'plants-web', 'github_full_name' => 'acme/plants-web']);
    plantsOnGitHub();
    $this->github = FakeReviewGitHub::start(PLANTS_HEAD);
    $this->github->files = array_fill_keys(array_column(plantFiles(), 'path'), 'UNVIEWED');
    $noor = ['__typename' => 'User', 'login' => 'noor-sand', 'name' => 'Noor Sand', 'avatarUrl' => null];
    $commit = fn (string $sha, string $title, string $at, string $parent): array => ['commit' => ['oid' => $sha, 'messageHeadline' => $title, 'committedDate' => $at, 'author' => ['name' => 'Noor Sand', 'user' => ['login' => 'noor-sand', 'name' => 'Noor Sand']], 'parents' => ['nodes' => [['oid' => $parent]]]]];
    $this->github->pull = [
        ...$this->github->pull, 'number' => 41, 'title' => 'PLANT-12: Remind people before a plant needs water', 'url' => 'https://github.com/acme/plants-web/pull/41', 'headRefName' => 'plant-12-remind-people', 'createdAt' => '2026-02-24T09:00:00Z',
        'body' => "People can now get a reminder the evening before a plant needs water. It is off by default.\n\n- **Daily command:** `plants:send-reminders` runs at 18:00.\n- **One switch per plant** on the page of the plant.\n\n## Not in this change\n\nText messages.",
        'additions' => 59, 'deletions' => 1, 'author' => $noor,
        'reviewRequests' => ['nodes' => [['requestedReviewer' => ['__typename' => 'User', 'login' => 'jane-cooper', 'name' => 'Jane Cooper', 'avatarUrl' => null]]]],
        'commits' => ['nodes' => [
            $commit(PLANTS_FIRST, 'Add the reminder', '2026-02-24T09:00:00Z', str_repeat('0', 40)),
            $commit(PLANTS_SECOND, 'Show the next watering', '2026-02-25T09:00:00Z', PLANTS_FIRST),
            $commit(PLANTS_HEAD, 'Compare the days', '2026-03-01T09:00:00Z', PLANTS_SECOND),
        ]],
    ];
    linearConnection();
    $ticket = ['identifier' => 'PLANT-12', 'title' => 'Remind people before a plant needs water', 'url' => 'https://linear.app/acme/issue/PLANT-12', 'teamKey' => 'PLANT', 'isTeamPrivate' => false, 'stateName' => 'In Review', 'stateColor' => '#2f9e5a', 'stateType' => 'started', 'stateProgress' => 0.67];
    $this->mock(LinearIssueClient::class, function ($client) use ($ticket): void {
        $client->shouldReceive('ticketsOfPullRequestOrFail')->andReturn(['PLANT-12']);
        $client->shouldReceive('ticketsOrFail')->andReturn(['person' => 'Jane Cooper', 'urlKey' => 'acme', 'cutOff' => [], 'teams' => [], 'tickets' => []]);
        $client->shouldReceive('ticketTextOrFail')->andReturn([
            'identifier' => 'PLANT-12', 'title' => $ticket['title'], 'url' => $ticket['url'],
            'description' => "People forget to water their plants, and then ask us why the app did not tell them.\n\n### What we want\n\n- A reminder the evening before a plant needs water.\n- Off by default, with a switch for each plant.\n- The evening is the evening of the person, not of the server.",
            'assigneeName' => 'Noor Sand', 'assigneeEmail' => 'noor@example.com',
            'ticket' => [...$ticket, 'priority' => 2, 'estimate' => 3, 'labels' => [['name' => 'Area: Reminders', 'color' => '#4cb782'], ['name' => 'Feature', 'color' => '#bb87fc']]],
            'parent' => null, 'children' => [], 'relations' => [], 'mentions' => [],
            'comments' => [['author' => 'Noor Sand', 'body' => '18:00 is a good time to start with.', 'createdAt' => '2026-02-23T09:00:00Z']],
        ]);
    });
    $url = 'https://github.com/acme/plants-web/pull/41';
    $task = YakTask::factory()->success()->create(['repo' => 'acme/plants-web', 'pr_url' => $url]);
    Artifact::factory()->create(['yak_task_id' => $task->id, 'type' => 'video', 'role' => 'cut', 'filename' => 'walkthrough.mp4']);
    Artifact::factory()->create(['yak_task_id' => $task->id, 'type' => 'screenshot', 'role' => 'screenshot', 'filename' => 'plant.png', 'caption' => 'The page with the switch']);
    VideoMetric::factory()->create(['yak_task_id' => $task->id, 'status' => VideoMetric::STATUS_RENDERED, 'duration_seconds' => 22]);
    $review = PrReview::factory()->create(['yak_task_id' => $task->id, 'repo' => 'acme/plants-web', 'pr_number' => 41, 'pr_url' => $url, 'commit_sha_reviewed' => PLANTS_HEAD, 'submitted_at' => now()->subHour(), 'summary' => "- The command and the switch do what the issue asks.\n- The time of day is fixed at 18:00 in the time zone of the server."]);
    PrReviewFinding::factory()->create(['pr_review_id' => $review->id, 'repo' => 'acme/plants-web', 'pr_number' => 41, 'pr_url' => $url, 'severity' => 'should_fix', 'file_path' => 'app/Services/WateringSchedule.php', 'line_number' => 17, 'body' => "People in another time zone get it on the wrong day.\n\nThe day is compared in the time zone of the server."]);
    $this->actingAs($this->jane);
});

it('saves the review of a pull request of somebody else', function (): void {
    $url = route('reviews.show', ['acme/plants-web', 41], absolute: false);
    // GitHub, Linear and the list of committers answer in jobs, one after the other.
    $this->get($url)->assertOk();
    $this->get($url)->assertOk();
    collect(reviewPageAnswers($url))->each(fn (string $address) => $this->getJson($address)->assertOk());

    SavedPage::matches('review-page/change', pageWithoutCopy($url), reviewPageAnswers($url));
});

it('saves the review with a running copy of the app', function (): void {
    config(['yak.deployments.hostname_suffix' => 'yak.test']);
    $repository = Repository::query()->where('slug', 'acme/plants-web')->sole();
    $set = ReviewCaseSet::factory()->for($repository)->ready([
        ['name' => 'A plant that needs water', 'kind' => 'page', 'page' => '/plants/1', 'reason' => 'The issue asks for a switch on this page.', 'source' => ['place' => 'issue:PLANT-12:5', 'quote' => 'with a switch for each plant'], 'setup' => 'php artisan plants:make --due=tomorrow', 'expect' => ['Remind me'], 'stand_ins' => ['The mail server']],
        ['name' => 'The daily command', 'kind' => 'command', 'command' => 'php artisan plants:send-reminders', 'reason' => 'It sends the reminders.', 'setup' => ''],
    ], ['The time of 18:00 is not checked.'])->create(['pr_number' => 41, 'head_sha' => PLANTS_HEAD]);
    ReviewCopy::factory()->running()->for($repository)->create([
        'pr_number' => 41, 'review_user_id' => $this->jane->id, 'hostname' => 't-plants.yak.example.com', 'current_commit_sha' => PLANTS_HEAD,
        'review_state' => ['latest_sha' => PLANTS_HEAD, 'base_sha' => PLANTS_FIRST],
    ]);
    $url = route('reviews.show', ['acme/plants-web', 41], absolute: false);
    $this->get($url)->assertOk();
    $this->get($url)->assertOk();
    collect(reviewPageAnswers($url))->each(fn (string $address) => $this->getJson($address)->assertOk());

    // The page opens the copy with a POST that answers like this read. The frame of the app shows something harmless.
    SavedPage::matches('review-page/app', $this->get($url), [...reviewPageAnswers($url), "POST {$url}/app" => "{$url}/app?side=head", "{$url}/app" => "{$url}/app?side=head", "{$url}/app/frame" => "{$url}/questions"]);
});

it('saves the review of the own pull request, in a repository where another person must approve', function (): void {
    $this->github->pull = [...$this->github->pull, 'viewerDidAuthor' => true, 'author' => ['__typename' => 'User', 'login' => 'jane-cooper', 'name' => 'Jane Cooper', 'avatarUrl' => null], 'reviewRequests' => ['nodes' => []]];
    $url = route('reviews.show', ['acme/plants-web', 41], absolute: false);
    $this->get($url)->assertOk();
    $this->get($url)->assertOk();
    collect(reviewPageAnswers($url))->each(fn (string $address) => $this->getJson($address)->assertOk());

    SavedPage::matches('review-page/own', pageWithoutCopy($url), reviewPageAnswers($url));
});
