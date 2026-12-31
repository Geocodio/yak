<?php

use App\Services\PullRequestDescription\ImageRenderer;
use App\Services\ReviewGraphics\ReviewPills;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;

function reviewsG4PillFile(): string
{
    $path = tempnam(sys_get_temp_dir(), 'pill');
    file_put_contents($path, "\x89PNG\r\n\x1a\nbody");
    test()->beforeApplicationDestroyed(fn (): bool => is_file($path) && unlink($path));

    return $path;
}

it('renders only the pills that are missing', function (): void {
    Storage::fake('artifacts');
    Storage::disk('artifacts')->put('review-pills/blocks-L1.png', "\x89PNG\r\n\x1a\nexisting");

    $renderer = Mockery::mock(ImageRenderer::class);
    $renderer->shouldReceive('render')
        ->once()
        ->with('PrLinePill', ['theme' => 'light', 'kind' => 'nit', 'label' => 'L88'])
        ->andReturn(reviewsG4PillFile());

    $isComplete = (new ReviewPills($renderer))->ensure([['blocks', 'L1'], ['nit', 'L88']]);

    expect($isComplete)->toBeTrue()
        ->and(Storage::disk('artifacts')->get('review-pills/nit-L88.png'))->toBe("\x89PNG\r\n\x1a\nbody")
        ->and(Storage::disk('artifacts')->get('review-pills/blocks-L1.png'))->toBe("\x89PNG\r\n\x1a\nexisting");
});

it('returns false when a render throws and keeps the others', function (): void {
    Storage::fake('artifacts');

    $renderer = Mockery::mock(ImageRenderer::class);
    $renderer->shouldReceive('render')->twice()->andReturnUsing(function (string $composition, array $props): string {
        if ($props['label'] === 'L2') {
            throw new RuntimeException('render failed');
        }

        return reviewsG4PillFile();
    });

    $isComplete = (new ReviewPills($renderer))->ensure([['nit', 'L1'], ['nit', 'L2']]);

    expect($isComplete)->toBeFalse();
    Storage::disk('artifacts')->assertExists('review-pills/nit-L1.png');
    Storage::disk('artifacts')->assertMissing('review-pills/nit-L2.png');
});

it('rejects invalid pills without rendering', function (): void {
    Storage::fake('artifacts');
    $renderer = Mockery::mock(ImageRenderer::class);
    $renderer->shouldNotReceive('render');

    expect((new ReviewPills($renderer))->ensure([['nit', 'L1'], ['bogus', 'L2']]))->toBeFalse();
});

it('serves an existing pill publicly with a long cache header', function (): void {
    Storage::fake('artifacts');
    Storage::disk('artifacts')->put('review-pills/should_fix-L88.png', "\x89PNG\r\n\x1a\nbody");

    $this->get(ReviewPills::url('should_fix', 'L88'))
        ->assertOk()
        ->assertHeader('Content-Type', 'image/png')
        ->assertHeader('Cache-Control', 'immutable, max-age=31536000, public');
});

it('answers 404 for a bad kind, a bad label or a missing file', function (string $url): void {
    Storage::fake('artifacts');
    Storage::disk('artifacts')->put('review-pills/nit-L88.png', "\x89PNG\r\n\x1a\nbody");
    // A stored file is not enough: only the four kinds are ever served.
    Storage::disk('artifacts')->put('review-pills/bogus-L88.png', "\x89PNG\r\n\x1a\nbody");

    $this->get($url)->assertNotFound();
})->with([
    'bad kind' => '/review-pills/bogus/L88.png',
    'no digits' => '/review-pills/nit/L.png',
    'no L' => '/review-pills/nit/88.png',
    'too long' => '/review-pills/nit/L1234567.png',
    'path separator' => '/review-pills/nit/L8%2F..%2Fx.png',
    'missing file' => '/review-pills/nit/L99.png',
]);

it('stores nothing when the render is empty or not a PNG', function (string $content): void {
    Storage::fake('artifacts');
    $renderer = Mockery::mock(ImageRenderer::class);
    $renderer->shouldReceive('render')->once()->andReturnUsing(function () use ($content): string {
        $path = tempnam(sys_get_temp_dir(), 'pill');
        file_put_contents($path, $content);

        return $path;
    });

    expect((new ReviewPills($renderer))->ensure([['nit', 'L1']]))->toBeFalse();
    Storage::disk('artifacts')->assertMissing('review-pills/nit-L1.png');
    expect(Storage::disk('artifacts')->allFiles('review-pills'))->toBe([]);
})->with(['empty' => '', 'text' => 'not a png']);

it('returns false when the write fails', function (): void {
    $disk = Mockery::mock(Filesystem::class);
    $disk->shouldReceive('exists')->andReturn(false);
    $disk->shouldReceive('put')->once()->andReturn(false);
    $disk->shouldReceive('delete')->andReturn(true);
    Storage::shouldReceive('disk')->with('artifacts')->andReturn($disk);

    $renderer = Mockery::mock(ImageRenderer::class);
    $renderer->shouldReceive('render')->once()->andReturn(reviewsG4PillFile());

    expect((new ReviewPills($renderer))->ensure([['nit', 'L1']]))->toBeFalse();
});

it('treats a label with a trailing newline as invalid', function (): void {
    expect(ReviewPills::isValid('nit', "L1\n"))->toBeFalse();
});

it('stops starting renders after the time limit', function (): void {
    Storage::fake('artifacts');
    $renderer = Mockery::mock(ImageRenderer::class);
    $renderer->shouldReceive('render')->once()->andReturnUsing(function (): string {
        test()->travel(120)->seconds();

        return reviewsG4PillFile();
    });

    expect((new ReviewPills($renderer))->ensure([['nit', 'L1'], ['nit', 'L2']]))->toBeFalse();
    Storage::disk('artifacts')->assertExists('review-pills/nit-L1.png');
    Storage::disk('artifacts')->assertMissing('review-pills/nit-L2.png');
});

it('returns false for a malformed element without rendering', function (): void {
    Storage::fake('artifacts');
    $renderer = Mockery::mock(ImageRenderer::class);
    $renderer->shouldNotReceive('render');

    expect((new ReviewPills($renderer))->ensure([['nit'], 'x', [1, 2]]))->toBeFalse();
});

it('answers 404 for an empty or non-PNG file at a valid name', function (string $content): void {
    Storage::fake('artifacts');
    Storage::disk('artifacts')->put('review-pills/nit-L88.png', $content);

    $this->get('/review-pills/nit/L88.png')->assertNotFound();
})->with(['empty' => '', 'text' => 'not a png']);

it('redraws a stored pill that is empty', function (): void {
    Storage::fake('artifacts');
    Storage::disk('artifacts')->put('review-pills/nit-L1.png', '');
    $renderer = Mockery::mock(ImageRenderer::class);
    $renderer->shouldReceive('render')->once()->andReturn(reviewsG4PillFile());

    expect((new ReviewPills($renderer))->ensure([['nit', 'L1']]))->toBeTrue()
        ->and(ReviewPills::isStored('nit', 'L1'))->toBeTrue();
});

it('returns false without throwing when the disk throws', function (): void {
    $disk = Mockery::mock(Filesystem::class);
    $disk->shouldReceive('exists')->andThrow(new RuntimeException('disk down'));
    Storage::shouldReceive('disk')->with('artifacts')->andReturn($disk);
    $renderer = Mockery::mock(ImageRenderer::class);
    $renderer->shouldNotReceive('render');

    expect((new ReviewPills($renderer))->ensure([['nit', 'L1']]))->toBeFalse();
});
