<?php

use App\DataTransferObjects\PullRequestChangeReport;
use App\Models\Artifact;
use App\Models\User;
use App\Models\VideoMetric;
use App\Models\YakTask;
use App\Services\PullRequestDescription\DescriptionImages;
use App\Services\PullRequestDescription\ImageRenderer;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

beforeEach(function (): void {
    Storage::fake('artifacts');

    // Records each render and writes a stand-in PNG, or throws when told to.
    $this->renderer = new class(base_path('video')) extends ImageRenderer
    {
        /** @var list<array{composition: string, props: array<string, mixed>, stagedFiles: array<string, string>}> */
        public array $calls = [];

        /** @var (Closure(string, array<string, mixed>): bool)|null */
        public ?Closure $failsWhen = null;

        public function render(string $composition, array $props, array $stagedFiles = []): string
        {
            if ($this->failsWhen !== null && ($this->failsWhen)($composition, $props)) {
                throw new RuntimeException('remotion exploded');
            }

            $this->calls[] = compact('composition', 'props', 'stagedFiles');
            $path = tempnam(sys_get_temp_dir(), 'pr-image');
            file_put_contents($path, 'png-bytes');

            return $path;
        }
    };
    $this->images = new DescriptionImages($this->renderer);
});

function reviewsG5Report(int $files): PullRequestChangeReport
{
    return PullRequestChangeReport::fromFiles(array_map(
        fn (int $number): array => ['filename' => $number % 2 === 0 ? "app/File{$number}.php" : "tests/File{$number}Test.php", 'additions' => 10, 'deletions' => 2],
        range(1, $files),
    ));
}

/** The keys that the video project's sample input of an image has, sorted as are the keys given. */
function reviewsG5SameKeys(array $props, string $fixture, ?Closure $of = null): void
{
    $sample = json_decode(file_get_contents(base_path("video/fixtures/pr/{$fixture}.json")), true);
    $keys = array_keys($of === null ? $sample : $of($sample));
    $given = array_keys($props);
    sort($keys);
    sort($given);

    expect($given)->toBe($keys);
}

/** @return list<string> */
function reviewsG5Images(YakTask $task): array
{
    return $task->artifacts()->role('pr-image')->orderBy('id')->pluck('filename')->all();
}

/** A warning on the yak log with this kind and error. */
function reviewsG5ExpectImageWarning(string $kind, string $error): void
{
    Log::shouldReceive('channel')->with('yak')->andReturnSelf();
    Log::shouldReceive('warning')->once()->withArgs(fn (string $message, array $context): bool => $context['kind'] === $kind && $context['error'] === $error);
}

it('draws the files map from 8 changed files, only when asked to render', function (): void {
    $task = YakTask::factory()->create();

    expect($this->images->changes($task, 'abc', reviewsG5Report(7)))->toBeNull()
        ->and($this->images->changes($task, 'abc', reviewsG5Report(8), render: false))->toBeNull()
        ->and($this->renderer->calls)->toBe([])
        ->and($this->images->changes($task, 'abcdef0123456789', reviewsG5Report(8)))->toHaveKeys(['light', 'dark'])
        ->and($this->renderer->calls[0]['composition'])->toBe('PrFilesMap')
        ->and(reviewsG5Images($task))->toBe(['changes-light-abcdef012345.png', 'changes-dark-abcdef012345.png'])
        ->and($this->renderer->calls[0]['props']['kinds'][0])->toMatchArray(['label' => 'Tests', 'files' => 4, 'additions' => 40, 'lines' => 48]);
    reviewsG5SameKeys($this->renderer->calls[0]['props'], 'files-light');
    reviewsG5SameKeys($this->renderer->calls[0]['props']['kinds'][0], 'files-light', fn (array $sample): array => $sample['kinds'][0]);
});

it('returns nothing and logs when the renderer fails', function (): void {
    $this->renderer->failsWhen = fn (): bool => true;
    $task = YakTask::factory()->create();
    reviewsG5ExpectImageWarning('changes', 'remotion exploded');

    expect($this->images->changes($task, 'abc', reviewsG5Report(8)))->toBeNull()
        ->and(reviewsG5Images($task))->toBe([]);
});

it('renders the header banner and card for the person who started the run, also on a follow-up', function (): void {
    $starter = User::factory()->create(['name' => 'Jane Doe', 'avatar_url' => 'https://avatars.example/m.png']);
    $root = YakTask::factory()->create(['author_user_id' => $starter->id, 'source' => 'linear', 'external_id' => 'LINEAR-PROJ-123', 'external_url' => 'https://linear.app/acme/issue/PROJ-123']);
    $followUp = YakTask::factory()->create(['parent_task_id' => $root->id, 'author_user_id' => User::factory(), 'source' => 'github', 'external_id' => 'x-followup-987']);

    $header = $this->images->header($followUp);
    $props = $this->renderer->calls[0]['props'];

    expect(array_column($this->renderer->calls, 'composition'))->toBe(['PrHeaderBanner', 'PrHeaderBanner', 'PrHeaderCard', 'PrHeaderCard'])
        ->and($props)->toMatchArray([
            'title' => 'Jane Doe', 'subtitle' => 'started this from PROJ-123', 'avatarUrl' => 'https://avatars.example/m.png',
            'initials' => 'JD', 'icon' => 'person', 'mascot' => 'mascot.png',
        ])
        ->and($this->renderer->calls[0]['stagedFiles'])->toBe(['mascot.png' => public_path('mascot.png')])
        ->and(reviewsG5Images($followUp))->toBe(['banner-light-static.png', 'banner-dark-static.png', 'header-light-static.png', 'header-dark-static.png'])
        ->and($header['isCard'])->toBeFalse()
        ->and($header['light'])->toContain('/artifacts/public/')
        ->and($header['dark'])->not->toBeNull()
        ->and($header['narrow']['light'])->not->toBe($header['light'])
        ->and($header['narrow']['dark'])->not->toBeNull();
    reviewsG5SameKeys($props, 'header-person-light');
});

it('returns whichever of banner and card renders, for an automated run', function (string $failing, bool $isCard, array $stored): void {
    $this->renderer->failsWhen = fn (string $composition): bool => $composition === $failing;
    $task = YakTask::factory()->create(['source' => 'sentry', 'external_id' => '99', 'context' => json_encode(['error' => 'TypeError in StatusBadge'])]);

    $header = $this->images->header($task);
    $props = $this->renderer->calls[0]['props'];

    expect([$header['isCard'], $header['narrow']])->toBe([$isCard, null])
        ->and(reviewsG5Images($task))->toBe($stored)
        ->and($props)->toMatchArray(['title' => 'Sentry alert', 'subtitle' => 'TypeError in StatusBadge', 'icon' => 'alert', 'avatarUrl' => null, 'initials' => null]);
    reviewsG5SameKeys($props, 'header-alert-light');
})->with([
    'banner fails' => ['PrHeaderBanner', true, ['header-light-static.png', 'header-dark-static.png']],
    'card fails' => ['PrHeaderCard', false, ['banner-light-static.png', 'banner-dark-static.png']],
]);

it('passes only https avatar addresses to the renderer', function (): void {
    $seen = [];

    foreach (['https://avatars.example/m.png', 'http://avatars.example/m.png', 'file:///etc/passwd', '//example.com/a.png', 'https:/nohost', '', null] as $avatar) {
        $this->renderer->calls = [];
        $this->images->header(YakTask::factory()->create(['author_user_id' => User::factory()->create(['avatar_url' => $avatar])->id, 'source' => 'manual']));
        $seen[] = $this->renderer->calls[0]['props']['avatarUrl'];
    }

    expect($seen)->toBe(['https://avatars.example/m.png', null, null, null, null, null, null]);
});

it('draws the header again without the avatar when the render with it fails', function (): void {
    $this->renderer->failsWhen = fn (string $composition, array $props): bool => $props['avatarUrl'] !== null;
    $author = User::factory()->create(['name' => 'Ann van Dam', 'avatar_url' => 'https://avatars.example/m.png']);

    $header = $this->images->header(YakTask::factory()->create(['author_user_id' => $author->id, 'source' => 'manual']));

    expect($header['isCard'])->toBeFalse()
        ->and(array_column(array_column($this->renderer->calls, 'props'), 'avatarUrl'))->toBe([null, null, null, null])
        ->and($this->renderer->calls[0]['props']['initials'])->toBe('AD');
});

it('returns nothing and logs when building the header text throws', function (): void {
    reviewsG5ExpectImageWarning('header', 'boom');
    $broken = new class extends YakTask
    {
        public function getAttribute($key)
        {
            return $key === 'source' ? throw new RuntimeException('boom') : parent::getAttribute($key);
        }
    };
    $broken->id = 7;

    expect($this->images->header($broken))->toBeNull();
});

it('renders one poster for each cut from the newest thumbnail, keeps the old one and only looks it up on request', function (): void {
    $task = YakTask::factory()->create();
    expect($this->images->poster($task))->toBeNull();

    Storage::disk('artifacts')->put("{$task->id}/thumb.webp", 'webp');
    Artifact::factory()->videoThumbnail()->create(['yak_task_id' => $task->id, 'filename' => 'thumb.webp', 'disk_path' => "{$task->id}/thumb.webp"]);
    expect($this->images->poster($task))->toBeNull();

    Artifact::factory()->videoCut()->create(['yak_task_id' => $task->id]);
    VideoMetric::create(['yak_task_id' => $task->id, 'status' => VideoMetric::STATUS_RENDERED, 'render_ms' => 1, 'duration_seconds' => 88.4]);
    expect($this->images->existingPoster($task))->toBeNull()
        ->and($this->renderer->calls)->toBe([]);

    $poster = $this->images->poster($task);
    $first = $task->artifacts()->role('pr-image')->sole();

    expect($poster)->toBe(['light' => $first->publicUrl(), 'dark' => null])
        ->and($this->renderer->calls[0]['props'])->toBe(['theme' => 'light', 'frame' => 'frame.webp', 'duration' => '1:28'])
        ->and($this->renderer->calls[0]['stagedFiles'])->toBe(['frame.webp' => Storage::disk('artifacts')->path("{$task->id}/thumb.webp")])
        ->and($this->images->poster($task))->toBe($poster)
        ->and($this->images->existingPoster($task))->toBe($poster)
        ->and($this->renderer->calls)->toHaveCount(1);
    reviewsG5SameKeys($this->renderer->calls[0]['props'], 'poster');

    Artifact::factory()->videoCut()->create(['yak_task_id' => $task->id]);
    expect($this->images->existingPoster($task))->toBeNull();

    $newer = $this->images->poster($task);

    expect($newer['light'])->not->toBe($poster['light'])
        ->and($this->images->existingPoster($task))->toBe($newer)
        ->and(reviewsG5Images($task))->toHaveCount(2)
        ->and(Storage::disk('artifacts')->exists((string) $first->disk_path))->toBeTrue();
});

it('draws the verdict card once for each review key', function (): void {
    $task = YakTask::factory()->create();
    $props = ['verdict' => 'clean', 'headline' => 'No problems found', 'commit' => 'a1b2c3d', 'counts' => [], 'details' => []];

    $urls = $this->images->verdict($task, 'first-a1b2c3d', $props);
    $artifacts = $task->artifacts()->role('pr-image')->orderBy('id')->get();

    expect(reviewsG5Images($task))->toBe(['verdict-light-first-a1b2c3d.png', 'verdict-dark-first-a1b2c3d.png'])
        ->and($urls)->toBe(['light' => $artifacts[0]->publicUrl(), 'dark' => $artifacts[1]->publicUrl()])
        ->and(array_column($this->renderer->calls, 'composition'))->toBe(['PrVerdictCard', 'PrVerdictCard'])
        ->and($this->renderer->calls[0]['props'])->toBe(['theme' => 'light', ...$props])
        ->and($this->images->verdict($task, 'first-a1b2c3d', $props))->toBe($urls)
        ->and($this->renderer->calls)->toHaveCount(2)
        ->and($this->images->verdict($task, 'deep-a1b2c3d', $props, render: false))->toBeNull();
});
