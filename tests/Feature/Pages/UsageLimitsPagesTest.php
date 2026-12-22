<?php

use App\Enums\TaskMode;
use App\Enums\TaskRunKind;
use App\Enums\ThreadBlockReason;
use App\Models\ClaudeAccount;
use App\Models\ClaudeAccountUsageSample;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Services\ClaudeAccounts\ClaudeModelCatalog;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Tests\Support\SavedPage;

/*
 * The usage limits page that the page tests (tests/Pages/usage-limits) open. UPDATE_PAGE_FIXTURES=1 saves it again.
 */

/**
 * Five weekly windows of readings for an account, two 5-hour windows a day, ending at the saved time.
 *
 * @param  array{weekEnd: string, targets: list<int>, intensity: list<float>, hasFiveHour: bool, lastReadMinutesAgo: int, currentWindow?: array{start: string, peak: float}, weeks?: int}  $shape
 */
function saveUsageHistory(ClaudeAccount $account, array $shape): void
{
    $now = CarbonImmutable::now();
    $lastRead = $now->subMinutes($shape['lastReadMinutesAgo']);
    $weekEnd = CarbonImmutable::parse($shape['weekEnd']);
    $weeks = $shape['weeks'] ?? 5;
    $cycle = [0.45, 0.9, 0.6, 1.0, 0.5, 0.8, 0.3, 0.7];
    $rows = [];
    $add = function (string $window, float $utilisation, CarbonImmutable $at, CarbonImmutable $resetsAt, string $status = 'allowed') use ($account, $lastRead, &$rows): void {
        if ($at->gt($lastRead)) {
            return;
        }

        $rows[] = [
            'claude_account_id' => $account->id, 'window' => $window, 'utilisation' => $utilisation, 'status' => $status,
            'resets_at' => $resetsAt, 'bucket_at' => $at->setTime($at->hour, intdiv($at->minute, 5) * 5), 'recorded_at' => $at,
        ];
    };

    for ($week = 0; $week < $weeks; $week++) {
        $end = $weekEnd->subWeeks($weeks - 1 - $week);
        $start = $end->subWeek();
        $target = $shape['targets'][$week + 5 - $weeks];
        $intensity = $shape['intensity'][$week + 5 - $weeks];
        $windowStarts = [];

        for ($day = 0; $day < 7; $day++) {
            foreach ([[$start->addDays($day)->setTime(9, 0), 0], [$start->addDays($day)->setTime(15, 0), 1]] as [$windowStart]) {
                if ($windowStart->gt($lastRead->subHour()) || ($shape['currentWindow'] ?? null) !== null && $windowStart->gte($now->startOfDay())) {
                    continue;
                }

                $windowStarts[] = $windowStart;
            }
        }

        foreach ($windowStarts as $index => $windowStart) {
            $peak = min(1.0, round($intensity * $cycle[$index % count($cycle)] * 1.1, 2));
            $weekly = round($target / 100 * ($index + 1) / count($windowStarts), 2);
            $isLimit = $peak >= 1.0;

            if ($shape['hasFiveHour']) {
                $add('five_hour', round($peak * 0.4, 2), $windowStart->addMinutes(20), $windowStart->addHours(5));
                $add('five_hour', $peak, $windowStart->addHours(4), $windowStart->addHours(5), $isLimit ? 'rejected' : 'allowed');
            }

            $add('seven_day', $weekly, $windowStart->addHours(4), $end, $target >= 100 && $index === count($windowStarts) - 1 ? 'rejected' : 'allowed');
        }
    }

    if (isset($shape['currentWindow'])) {
        $windowStart = CarbonImmutable::parse($shape['currentWindow']['start']);
        $add('five_hour', 0.2, $windowStart->addMinutes(10), $windowStart->addHours(5));
        $add('five_hour', $shape['currentWindow']['peak'], $lastRead, $windowStart->addHours(5));
        $add('seven_day', $shape['targets'][4] / 100, $lastRead, $weekEnd);
    }

    ClaudeAccountUsageSample::query()->insert($rows);
}

beforeEach(function (): void {
    SavedPage::start();
    // The runs below name these models, so a newer seed list never leaves one without a label.
    Cache::forever(ClaudeModelCatalog::CACHE_KEY, [
        ['id' => 'claude-fable-5-2', 'family' => 'fable', 'label' => 'Fable 5.2', 'createdAt' => '2026-05-01T00:00:00Z'],
        ['id' => 'claude-opus-5-5', 'family' => 'opus', 'label' => 'Opus 5.5', 'createdAt' => '2026-05-01T00:00:00Z'],
        ['id' => 'claude-sonnet-5-5', 'family' => 'sonnet', 'label' => 'Sonnet 5.5', 'createdAt' => '2026-05-01T00:00:00Z'],
        ['id' => 'claude-haiku-5-5', 'family' => 'haiku', 'label' => 'Haiku 5.5', 'createdAt' => '2026-05-01T00:00:00Z'],
    ]);
    $this->jane = User::factory()->admin()->create(['name' => 'Jane Cooper', 'email' => 'jane@example.com']);
    $this->actingAs($this->jane);
});

it('saves the usage limits of a shared account near its limit, an own account and a weekly-only account', function (): void {
    $shared = ClaudeAccount::factory()->system()->create(['name' => 'Yak', 'icon' => 'bot', 'color' => 'slate']);
    $work = ClaudeAccount::factory()->create(['owner_user_id' => $this->jane->id, 'name' => 'Work', 'icon' => 'briefcase', 'color' => 'amber']);
    $personal = ClaudeAccount::factory()->create(['owner_user_id' => $this->jane->id, 'name' => 'Personal', 'icon' => 'home', 'color' => 'teal']);
    ClaudeAccount::factory()->create(['name' => 'Priya Personal']);
    ClaudeAccount::factory()->apiKey()->create(['owner_user_id' => $this->jane->id, 'name' => 'Build key']);
    Thread::factory()->count(3)->create(['claude_account_id' => $shared->id, 'blocked_reason' => ThreadBlockReason::UsageLimit, 'blocked_at' => now()]);

    saveUsageHistory($shared, ['weekEnd' => '2026-03-05 09:00:00', 'targets' => [88, 100, 72, 96, 81], 'intensity' => [0.74, 0.95, 0.6, 0.92, 0.8], 'hasFiveHour' => true, 'lastReadMinutesAgo' => 1, 'currentWindow' => ['start' => '2026-03-02 05:20:00', 'peak' => 0.93]]);
    saveUsageHistory($work, ['weekEnd' => '2026-03-06 06:00:00', 'targets' => [61, 74, 58, 83, 41], 'intensity' => [0.55, 0.68, 0.5, 0.76, 0.5], 'hasFiveHour' => true, 'lastReadMinutesAgo' => 6, 'currentWindow' => ['start' => '2026-03-02 07:10:00', 'peak' => 0.38]]);
    saveUsageHistory($personal, ['weekEnd' => '2026-03-04 18:00:00', 'targets' => [35, 52, 28, 47, 22], 'intensity' => [0.38, 0.5, 0.32, 0.45, 0.3], 'hasFiveHour' => false, 'lastReadMinutesAgo' => 102]);
    ClaudeAccountUsageSample::factory()->for($shared)->at(CarbonImmutable::now()->subMinute())->create(['window' => 'fable', 'utilisation' => 0.64, 'resets_at' => '2026-03-05 09:00:00']);

    $deepReview = fn (string $title, int $number, float $cost, int $daysAgo): TaskRun => TaskRun::factory()->create([
        'yak_task_id' => YakTask::factory()->create(['mode' => TaskMode::Review, 'repo' => 'acme/api', 'pr_number' => $number, 'title' => $title, 'thread_id' => null]),
        'claude_account_id' => $shared->id, 'kind' => TaskRunKind::ReviewDeep, 'started_at' => now()->subDays($daysAgo), 'cost_usd' => $cost, 'recorded_cost_usd' => 0,
        'model_usage' => ['claude-opus-5-5' => ['input' => 0, 'output' => 600, 'cache_read' => 0, 'cache_creation' => 0, 'cost_usd' => $cost * 0.6], 'claude-fable-5-2' => ['input' => 0, 'output' => 200, 'cache_read' => 0, 'cache_creation' => 0, 'cost_usd' => $cost * 0.4]],
        'part_usage' => ['logic' => ['claude-fable-5-2' => ['input' => 0, 'output' => 200, 'cache_read' => 0, 'cache_creation' => 0]], 'proving' => ['claude-opus-5-5' => ['input' => 0, 'output' => 400, 'cache_read' => 0, 'cache_creation' => 0]], 'planning' => ['claude-opus-5-5' => ['input' => 0, 'output' => 200, 'cache_read' => 0, 'cache_creation' => 0]]],
    ]);
    foreach (range(1, 12) as $index) {
        $deepReview("Pull request {$index}", 800 + $index, 1.0 + $index / 2, $index % 10);
    }
    foreach ([[TaskRunKind::Review, 0.48, 30], [TaskRunKind::Initial, 0.64, 25], [TaskRunKind::Setup, 0.4, 4]] as [$kind, $cost, $count]) {
        TaskRun::factory()->count($count)->create(['claude_account_id' => $shared->id, 'kind' => $kind, 'started_at' => now()->subDays(3), 'cost_usd' => $cost, 'recorded_cost_usd' => 0]);
    }
    TaskRun::factory()->count(6)->create(['claude_account_id' => $work->id, 'kind' => TaskRunKind::FollowUp, 'started_at' => now()->subDays(2), 'cost_usd' => 0, 'recorded_cost_usd' => 1.5]);

    SavedPage::matches('usage-limits/index', $this->get(route('usage')), optionalProps: [
        'usageDetail' => route('usage', ['detail' => ['account' => $shared->id, 'group' => 'deep', 'days' => 14, 'limit' => 10]]),
    ]);
});

it('saves the usage limits of a person who only has the shared account and a short history', function (): void {
    $shared = ClaudeAccount::factory()->system()->create(['name' => 'Yak', 'icon' => 'bot', 'color' => 'slate']);
    saveUsageHistory($shared, ['weekEnd' => '2026-03-05 09:00:00', 'targets' => [0, 0, 0, 0, 30], 'intensity' => [0, 0, 0, 0, 0.5], 'hasFiveHour' => true, 'lastReadMinutesAgo' => 20, 'weeks' => 1]);

    SavedPage::matches('usage-limits/filling', $this->get(route('usage')));
});

it('saves the usage limits page without any account', function (): void {
    SavedPage::matches('usage-limits/empty', $this->get(route('usage')));
});
