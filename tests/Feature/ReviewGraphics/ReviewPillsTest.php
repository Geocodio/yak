<?php

use App\Services\PullRequestDescription\ImageRenderer;
use App\Services\ReviewGraphics\ReviewPills;
use Illuminate\Support\Facades\Storage;

function reviewPillPngFile(): string
{
    $path = tempnam(sys_get_temp_dir(), 'pill');
    file_put_contents($path, 'PNG-bytes');

    return $path;
}

it('renders only the pills that are missing', function (): void {
    Storage::fake('artifacts');
    Storage::disk('artifacts')->put('review-pills/blocks-L1.png', 'existing');

    $renderer = Mockery::mock(ImageRenderer::class);
    $renderer->shouldReceive('render')
        ->once()
        ->with('PrLinePill', ['theme' => 'light', 'kind' => 'nit', 'label' => 'L88'])
        ->andReturn(reviewPillPngFile());

    $isComplete = (new ReviewPills($renderer))->ensure([['blocks', 'L1'], ['nit', 'L88']]);

    expect($isComplete)->toBeTrue()
        ->and(Storage::disk('artifacts')->get('review-pills/nit-L88.png'))->toBe('PNG-bytes')
        ->and(Storage::disk('artifacts')->get('review-pills/blocks-L1.png'))->toBe('existing');
});

it('returns false when a render throws and keeps the others', function (): void {
    Storage::fake('artifacts');

    $renderer = Mockery::mock(ImageRenderer::class);
    $renderer->shouldReceive('render')->twice()->andReturnUsing(function (string $composition, array $props): string {
        if ($props['label'] === 'L2') {
            throw new RuntimeException('render failed');
        }

        return reviewPillPngFile();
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
    Storage::disk('artifacts')->put('review-pills/should_fix-L88.png', 'PNG-bytes');

    $this->get(ReviewPills::url('should_fix', 'L88'))
        ->assertOk()
        ->assertHeader('Content-Type', 'image/png')
        ->assertHeader('Cache-Control', 'immutable, max-age=31536000, public');
});

it('answers 404 for a bad kind, a bad label or a missing file', function (string $url): void {
    Storage::fake('artifacts');
    Storage::disk('artifacts')->put('review-pills/nit-L88.png', 'PNG-bytes');

    $this->get($url)->assertNotFound();
})->with([
    'bad kind' => '/review-pills/bogus/L88.png',
    'no digits' => '/review-pills/nit/L.png',
    'no L' => '/review-pills/nit/88.png',
    'too long' => '/review-pills/nit/L1234567.png',
    'path separator' => '/review-pills/nit/L8%2F..%2Fx.png',
    'missing file' => '/review-pills/nit/L99.png',
]);
