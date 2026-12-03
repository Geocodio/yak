<?php

use App\DataTransferObjects\PullRequestChangeReport;
use App\DataTransferObjects\PullRequestRiskReport;
use App\Models\Artifact;
use App\Models\User;
use App\Models\VideoMetric;
use App\Models\YakTask;
use App\Services\PullRequestDescription\DescriptionImages;
use App\Services\PullRequestDescription\ImageRenderer;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/** Records each render and writes a stand-in PNG, or throws when told to. */
class RecordingImageRenderer extends ImageRenderer
{
    /** @var list<array{composition: string, props: array<string, mixed>, stagedFiles: array<string, string>}> */
    public array $calls = [];

    public bool $fails = false;

    /** @var list<string> */
    public array $failingCompositions = [];

    /** @var (Closure(array<string, mixed>): bool)|null */
    public ?Closure $failsWhen = null;

    public function __construct()
    {
        parent::__construct(base_path('video'));
    }

    public function render(string $composition, array $props, array $stagedFiles = []): string
    {
        if ($this->fails || in_array($composition, $this->failingCompositions, true) || ($this->failsWhen !== null && ($this->failsWhen)($props))) {
            throw new RuntimeException('remotion exploded');
        }

        $this->calls[] = compact('composition', 'props', 'stagedFiles');
        $path = tempnam(sys_get_temp_dir(), 'pr-image');
        file_put_contents($path, 'png-bytes');

        return $path;
    }
}

function descriptionImages(): array
{
    Storage::fake('artifacts');
    $renderer = new RecordingImageRenderer;

    return [new DescriptionImages($renderer), $renderer, YakTask::factory()->create()];
}

function highRiskReport(string $level = 'high'): PullRequestRiskReport
{
    $areas = array_map(fn (int $number): array => [
        'name' => "Area {$number}", 'level' => 'high', 'additions' => 5, 'deletions' => 1, 'files' => ["app/File{$number}.php"],
    ], [1, 2, 3, 4, 5]);

    return PullRequestRiskReport::profiled($level, 20, [['level' => $level, 'files' => 5, 'lines' => 30], ['level' => 'none', 'files' => 15, 'lines' => 90]], $areas);
}

function changeReportOfFiles(int $count): PullRequestChangeReport
{
    return PullRequestChangeReport::fromFiles(array_map(
        fn (int $number): array => ['filename' => $number % 2 === 0 ? "app/File{$number}.php" : "tests/File{$number}Test.php", 'additions' => 10, 'deletions' => 2],
        range(1, $count),
    ));
}

/** @return list<string> */
function fixtureKeys(string $name): array
{
    $keys = array_keys(json_decode(file_get_contents(base_path("video/fixtures/pr/{$name}.json")), true));
    sort($keys);

    return $keys;
}

function sortedKeys(array $props): array
{
    $keys = array_keys($props);
    sort($keys);

    return $keys;
}

it('renders a light and a dark risk map once per commit and returns their public URLs', function (): void {
    [$images, $renderer, $task] = descriptionImages();

    $urls = $images->risk($task, '0123456789abcdef', highRiskReport());
    $artifacts = $task->artifacts()->role('pr-image')->orderBy('id')->get();

    expect($artifacts->pluck('filename')->all())->toBe(['risk-light-0123456789ab.png', 'risk-dark-0123456789ab.png'])
        ->and($artifacts->every(fn (Artifact $artifact): bool => $artifact->public_token !== null))->toBeTrue()
        ->and($urls)->toBe(['light' => $artifacts[0]->publicUrl(), 'dark' => $artifacts[1]->publicUrl()])
        ->and(Storage::disk('artifacts')->get("{$task->id}/risk-dark-0123456789ab.png"))->toBe('png-bytes');

    expect($images->risk($task, '0123456789abcdef', highRiskReport()))->toBe($urls)
        ->and($renderer->calls)->toHaveCount(2);

    $images->risk($task, 'fedcba9876543210', highRiskReport());
    expect($renderer->calls)->toHaveCount(4);
});

it('passes the real attention file count and the first three areas to the risk map', function (): void {
    [$images, $renderer, $task] = descriptionImages();

    $images->risk($task, 'a1b2c3d4e5f6', highRiskReport('medium'));
    $props = $renderer->calls[0]['props'];

    expect($renderer->calls[0]['composition'])->toBe('PrRiskMap')
        ->and($props['theme'])->toBe('light')
        ->and($props['attentionFiles'])->toBe(5)
        ->and($props['areas'])->toHaveCount(3)
        ->and($props['moreAreas'])->toBe(2)
        ->and(sortedKeys($props))->toBe(fixtureKeys('risk-light'))
        ->and(sortedKeys($props['areas'][0]))->toBe(sortedKeys(json_decode(file_get_contents(base_path('video/fixtures/pr/risk-light.json')), true)['areas'][0]))
        ->and(sortedKeys($props['levels'][0]))->toBe(sortedKeys(json_decode(file_get_contents(base_path('video/fixtures/pr/risk-light.json')), true)['levels'][0]));
});

it('draws no risk map for a low level, an unprofiled report or a repository without areas', function (): void {
    [$images, $renderer, $task] = descriptionImages();

    expect($images->risk($task, 'abc', highRiskReport('low')))->toBeNull()
        ->and($images->risk($task, 'abc', PullRequestRiskReport::withoutReport('no-profile', 20)))->toBeNull()
        ->and($images->risk($task, 'abc', PullRequestRiskReport::profiled(null, 3, [], [])))->toBeNull()
        ->and($renderer->calls)->toBe([]);
});

it('draws the files map from 8 changed files', function (): void {
    [$images, $renderer, $task] = descriptionImages();

    expect($images->changes($task, 'abc', changeReportOfFiles(7)))->toBeNull()
        ->and($renderer->calls)->toBe([])
        ->and($images->changes($task, 'abcdef', changeReportOfFiles(8)))->toHaveKeys(['light', 'dark']);

    $props = $renderer->calls[0]['props'];
    expect($renderer->calls[0]['composition'])->toBe('PrFilesMap')
        ->and(sortedKeys($props))->toBe(fixtureKeys('files-light'))
        ->and($props['kinds'][0])->toMatchArray(['label' => 'Tests', 'files' => 4, 'additions' => 40, 'lines' => 48])
        ->and(sortedKeys($props['kinds'][0]))->toBe(sortedKeys(json_decode(file_get_contents(base_path('video/fixtures/pr/files-light.json')), true)['kinds'][0]));
});

it('returns null and logs when the renderer fails', function (): void {
    [$images, $renderer, $task] = descriptionImages();
    $renderer->fails = true;
    Log::shouldReceive('channel')->with('yak')->andReturnSelf();
    Log::shouldReceive('warning')->once()->withArgs(fn (string $message, array $context): bool => $context['kind'] === 'risk' && $context['error'] === 'remotion exploded');

    expect($images->risk($task, 'abc', highRiskReport()))->toBeNull()
        ->and($task->artifacts()->role('pr-image')->count())->toBe(0);
});

it('renders the header banner and card for the person who started the run', function (): void {
    [$images, $renderer] = descriptionImages();
    $author = User::factory()->create(['name' => 'Jane Doe', 'avatar_url' => 'https://avatars.example/m.png']);
    $task = YakTask::factory()->create([
        'author_user_id' => $author->id, 'source' => 'linear', 'external_id' => 'LINEAR-PROJ-123', 'external_url' => 'https://linear.app/acme/issue/PROJ-123',
    ]);

    $header = $images->header($task);
    $props = $renderer->calls[0]['props'];

    expect($renderer->calls[0]['composition'])->toBe('PrHeaderBanner')
        ->and(array_column($renderer->calls, 'composition'))->toBe(['PrHeaderBanner', 'PrHeaderBanner', 'PrHeaderCard', 'PrHeaderCard'])
        ->and($props)->toMatchArray([
            'title' => 'Jane Doe', 'subtitle' => 'started this from PROJ-123', 'avatarUrl' => 'https://avatars.example/m.png',
            'initials' => 'JD', 'icon' => 'person', 'mascot' => 'mascot.png',
        ])
        ->and(sortedKeys($props))->toBe(fixtureKeys('header-person-light'))
        ->and($renderer->calls[0]['stagedFiles'])->toBe(['mascot.png' => public_path('mascot.png')])
        ->and($task->artifacts()->role('pr-image')->pluck('filename')->all())->toBe(['banner-light-static.png', 'banner-dark-static.png', 'header-light-static.png', 'header-dark-static.png'])
        ->and($header['isCard'])->toBeFalse()
        ->and($header['light'])->toContain('/artifacts/public/')
        ->and($header['dark'])->not->toBeNull()
        ->and($header['narrow']['light'])->not->toBe($header['light'])
        ->and($header['narrow']['dark'])->not->toBeNull();
});

it('returns the card alone when the banner fails to render, and the banner alone when the card fails', function (): void {
    [$images, $renderer] = descriptionImages();
    $task = YakTask::factory()->create(['source' => 'sentry', 'external_id' => '99', 'context' => json_encode(['error' => 'TypeError in StatusBadge'])]);
    $renderer->failingCompositions = ['PrHeaderBanner'];

    $cardOnly = $images->header($task);

    expect($cardOnly['isCard'])->toBeTrue()
        ->and($cardOnly['narrow'])->toBeNull()
        ->and($task->artifacts()->role('pr-image')->pluck('filename')->all())->toBe(['header-light-static.png', 'header-dark-static.png']);

    [$images, $renderer] = descriptionImages();
    $task = YakTask::factory()->create(['source' => 'sentry', 'external_id' => '99', 'context' => json_encode(['error' => 'TypeError in StatusBadge'])]);
    $renderer->failingCompositions = ['PrHeaderCard'];

    $bannerOnly = $images->header($task);

    expect($bannerOnly['isCard'])->toBeFalse()
        ->and($bannerOnly['narrow'])->toBeNull()
        ->and($task->artifacts()->role('pr-image')->pluck('filename')->all())->toBe(['banner-light-static.png', 'banner-dark-static.png']);
});

it('renders the header card for an automated run', function (): void {
    [$images, $renderer] = descriptionImages();
    $task = YakTask::factory()->create(['source' => 'sentry', 'external_id' => '99', 'context' => json_encode(['error' => 'TypeError in StatusBadge'])]);

    $images->header($task);

    expect($renderer->calls[0]['props'])->toMatchArray(['title' => 'Sentry alert', 'subtitle' => 'TypeError in StatusBadge', 'icon' => 'alert', 'avatarUrl' => null, 'initials' => null])
        ->and(sortedKeys($renderer->calls[0]['props']))->toBe(fixtureKeys('header-alert-light'));
});

it('renders the poster from the newest thumbnail and cut, and a new one after a newer cut, keeping the old one', function (): void {
    [$images, $renderer, $task] = descriptionImages();

    expect($images->poster($task))->toBeNull();

    Storage::disk('artifacts')->put("{$task->id}/walkthrough-thumbnail.jpg", 'jpeg');
    $thumbnail = Artifact::factory()->videoThumbnail()->create(['yak_task_id' => $task->id, 'disk_path' => "{$task->id}/walkthrough-thumbnail.jpg"]);
    expect($images->poster($task))->toBeNull();

    $cut = Artifact::factory()->videoCut()->create(['yak_task_id' => $task->id, 'created_at' => now()->subMinute()]);
    VideoMetric::create(['yak_task_id' => $task->id, 'status' => VideoMetric::STATUS_RENDERED, 'render_ms' => 1, 'duration_seconds' => 88.4]);

    $poster = $images->poster($task);
    $props = $renderer->calls[0]['props'];

    expect($poster['dark'])->toBeNull()
        ->and($poster['light'])->toBe($task->artifacts()->role('pr-image')->first()->publicUrl())
        ->and($props)->toBe(['theme' => 'light', 'frame' => 'frame.jpg', 'duration' => '1:28'])
        ->and(sortedKeys($props))->toBe(fixtureKeys('poster'))
        ->and($renderer->calls[0]['stagedFiles'])->toBe(['frame.jpg' => Storage::disk('artifacts')->path("{$task->id}/walkthrough-thumbnail.jpg")]);

    $images->poster($task);
    expect($renderer->calls)->toHaveCount(1)
        ->and($images->existingPoster($task))->toBe($poster);

    $first = $task->artifacts()->role('pr-image')->first();
    Artifact::factory()->videoCut()->create(['yak_task_id' => $task->id, 'created_at' => now()->addMinute()]);
    expect($images->existingPoster($task))->toBeNull();

    $newer = $images->poster($task);

    expect($renderer->calls)->toHaveCount(2)
        ->and($newer['light'])->not->toBe($poster['light'])
        ->and($images->existingPoster($task))->toBe($newer)
        ->and($task->artifacts()->role('pr-image')->count())->toBe(2)
        ->and(Storage::disk('artifacts')->exists((string) $first->disk_path))->toBeTrue();
});

it('looks up a poster without rendering one', function (): void {
    [$images, $renderer, $task] = descriptionImages();
    Storage::disk('artifacts')->put("{$task->id}/walkthrough-thumbnail.jpg", 'jpeg');
    Artifact::factory()->videoThumbnail()->create(['yak_task_id' => $task->id, 'disk_path' => "{$task->id}/walkthrough-thumbnail.jpg"]);
    Artifact::factory()->videoCut()->create(['yak_task_id' => $task->id]);

    expect($images->existingPoster($task))->toBeNull()
        ->and($renderer->calls)->toBe([]);
});

it('stages a thumbnail under its own file type', function (): void {
    [$images, $renderer, $task] = descriptionImages();
    Storage::disk('artifacts')->put("{$task->id}/thumb.webp", 'webp');
    Artifact::factory()->videoThumbnail()->create(['yak_task_id' => $task->id, 'filename' => 'thumb.webp', 'disk_path' => "{$task->id}/thumb.webp"]);
    Artifact::factory()->videoCut()->create(['yak_task_id' => $task->id]);

    $images->poster($task);

    expect($renderer->calls[0]['props']['frame'])->toBe('frame.webp')
        ->and(array_keys($renderer->calls[0]['stagedFiles']))->toBe(['frame.webp']);
});

it('passes only https avatar addresses to the header card', function (?string $avatar, ?string $expected): void {
    [$images, $renderer] = descriptionImages();
    $author = User::factory()->create(['name' => 'Jane Doe', 'avatar_url' => $avatar]);
    $task = YakTask::factory()->create(['author_user_id' => $author->id, 'source' => 'manual']);

    $images->header($task);

    expect($renderer->calls[0]['props']['avatarUrl'])->toBe($expected);
})->with([
    'https' => ['https://avatars.example/m.png', 'https://avatars.example/m.png'],
    'http' => ['http://avatars.example/m.png', null],
    'file' => ['file:///etc/passwd', null],
    'protocol relative' => ['//example.com/a.png', null],
    'empty' => ['', null],
    'none' => [null, null],
]);

it('draws the header images again without the avatar when the render with it fails', function (): void {
    [$images, $renderer] = descriptionImages();
    $renderer->failsWhen = fn (array $props): bool => $props['avatarUrl'] !== null;
    $author = User::factory()->create(['name' => 'Jane Doe', 'avatar_url' => 'https://avatars.example/m.png']);
    $task = YakTask::factory()->create(['author_user_id' => $author->id, 'source' => 'manual']);

    $card = $images->header($task);

    expect($card)->not->toBeNull()
        ->and($renderer->calls)->toHaveCount(4)
        ->and(array_column(array_column($renderer->calls, 'props'), 'avatarUrl'))->toBe([null, null, null, null])
        ->and($renderer->calls[0]['props']['initials'])->toBe('JD');
});

it('draws the header card of a follow-up from the root task', function (): void {
    [$images, $renderer] = descriptionImages();
    $starter = User::factory()->create(['name' => 'Jane Doe', 'avatar_url' => 'https://avatars.example/m.png']);
    $reviewer = User::factory()->create(['name' => 'Rita Reviewer', 'avatar_url' => 'https://avatars.example/r.png']);
    $root = YakTask::factory()->create(['author_user_id' => $starter->id, 'source' => 'linear', 'external_id' => 'LINEAR-PROJ-123', 'external_url' => 'https://linear.app/acme/issue/PROJ-123']);
    $followUp = YakTask::factory()->create(['parent_task_id' => $root->id, 'author_user_id' => $reviewer->id, 'author_name' => 'Rita Reviewer', 'source' => 'github', 'external_id' => 'LINEAR-PROJ-123-followup-987', 'external_url' => 'https://github.test/c']);

    $images->header($followUp);

    expect($renderer->calls[0]['props'])->toMatchArray(['title' => 'Jane Doe', 'subtitle' => 'started this from PROJ-123', 'avatarUrl' => 'https://avatars.example/m.png'])
        ->and($followUp->artifacts()->role('pr-image')->count())->toBe(4);
});

it('returns null and logs when building the header text throws', function (): void {
    [$images] = descriptionImages();
    Log::shouldReceive('channel')->with('yak')->andReturnSelf();
    Log::shouldReceive('warning')->once()->withArgs(fn (string $message, array $context): bool => $context['kind'] === 'header' && $context['error'] === 'boom');

    $broken = new class extends YakTask
    {
        public function getAttribute($key)
        {
            if ($key === 'source') {
                throw new RuntimeException('boom');
            }

            return parent::getAttribute($key);
        }
    };
    $broken->id = 7;

    expect($images->header($broken))->toBeNull();
});

it('draws the verdict card once per review key with the card composition', function (): void {
    [$images, $renderer, $task] = descriptionImages();
    $props = ['verdict' => 'clean', 'headline' => 'No problems found', 'commit' => 'a1b2c3d', 'counts' => [], 'details' => []];

    $urls = $images->verdict($task, 'first-a1b2c3d', $props);
    $artifacts = $task->artifacts()->role('pr-image')->orderBy('id')->get();

    expect($artifacts->pluck('filename')->all())->toBe(['verdict-light-first-a1b2c3d.png', 'verdict-dark-first-a1b2c3d.png'])
        ->and($urls)->toBe(['light' => $artifacts[0]->publicUrl(), 'dark' => $artifacts[1]->publicUrl()])
        ->and(array_column($renderer->calls, 'composition'))->toBe(['PrVerdictCard', 'PrVerdictCard'])
        ->and($renderer->calls[0]['props'])->toBe(['theme' => 'light', ...$props])
        ->and($images->verdict($task, 'first-a1b2c3d', $props))->toBe($urls)
        ->and($renderer->calls)->toHaveCount(2)
        ->and($images->verdict($task, 'deep-a1b2c3d', $props, render: false))->toBeNull();
});
