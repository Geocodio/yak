<?php

use App\Events\ThreadActivity;
use App\Events\ThreadEventBroadcast;
use App\Models\Thread;
use App\Models\ThreadEvent;
use App\Models\User;
use App\Services\Threads\StepImages;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;

require_once __DIR__ . '/Realtime/RealtimeRedis.php';

const STEP_IMAGE = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

beforeEach(function () {
    config(['yak.threads.realtime_key_prefix' => parallelToken() . ':']);
    useThrowawayRedis();
    Event::fake([ThreadEventBroadcast::class]);
    Storage::fake('artifacts');
    $this->owner = User::factory()->create();
    $this->thread = Thread::factory()->private($this->owner)->create();
});

afterEach(fn () => stopThrowawayRedis());

function imagePart(string $data = STEP_IMAGE): array
{
    return ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => 'image/png', 'data' => $data]];
}

/**
 * The stored event of a tool result with this content.
 *
 * @param  list<array<string, mixed>>  $content
 * @return array<string, mixed>
 */
function resultWith(Thread $thread, array $content): array
{
    event(new ThreadActivity($thread, 1, 1, ['type' => 'user', 'message' => ['content' => [['type' => 'tool_result', 'tool_use_id' => 'toolu_1', 'content' => $content]]]]));

    return ThreadEvent::query()->where('thread_id', $thread->id)->latest('sequence')->firstOrFail()->payload;
}

it('keeps an image a tool returned and serves it to people who can read the thread', function () {
    $payload = resultWith($this->thread, [imagePart()]);

    expect($payload['text'])->toBe('')
        ->and($payload['images'])->toHaveCount(1)
        ->and($payload['images'][0])->toMatchArray(['width' => 1, 'height' => 1])
        ->and(json_encode($payload))->not->toContain(STEP_IMAGE);

    $response = $this->actingAs($this->owner)->get($payload['images'][0]['url'])
        ->assertOk()
        ->assertHeader('Content-Type', 'image/png')
        ->assertHeader('X-Content-Type-Options', 'nosniff');
    expect(file_get_contents($response->baseResponse->getFile()->getPathname()))->toBe(base64_decode(STEP_IMAGE));

    $this->actingAs(User::factory()->create())->get($payload['images'][0]['url'])->assertNotFound();
});

it('serves the image to the phone app', function () {
    [$user, $device] = embedPhone();
    $url = resultWith(Thread::factory()->private($user)->create(), [imagePart()])['images'][0]['url'];

    actingAsEmbed(embedSessionData($user, $device));

    $this->get($url)->assertOk();
});

it('keeps the text beside several images, and the same image once', function () {
    $payload = resultWith($this->thread, [['type' => 'text', 'text' => 'Took 2 screenshots.'], imagePart(), imagePart()]);

    expect($payload['text'])->toBe('Took 2 screenshots.')
        ->and($payload['images'])->toHaveCount(2)
        ->and(Storage::disk('artifacts')->allFiles(StepImages::DIRECTORY))->toHaveCount(1);
});

it('does not keep data that is not a raster image', function (string $bytes) {
    $payload = resultWith($this->thread, [imagePart(base64_encode($bytes))]);

    expect($payload)->not->toHaveKey('images')
        ->and(Storage::disk('artifacts')->allFiles())->toBe([]);
})->with(['html' => '<script>alert(1)</script>', 'svg' => '<svg xmlns="http://www.w3.org/2000/svg" width="9" height="9"/>', 'nothing' => '']);

it('still publishes the result when the image cannot be stored', function () {
    Storage::shouldReceive('disk->put')->andReturnFalse();

    expect(resultWith($this->thread, [['type' => 'text', 'text' => 'Done.'], imagePart()]))
        ->toMatchArray(['text' => 'Done.'])
        ->not->toHaveKey('images');
});

it('still publishes the result when the folder of the thread cannot be created', function () {
    // A file stands where the folder goes, so creating the folder throws.
    Storage::disk('artifacts')->put(StepImages::DIRECTORY, 'x');

    expect(resultWith($this->thread, [['type' => 'text', 'text' => 'Done.'], imagePart()]))
        ->toMatchArray(['text' => 'Done.'])
        ->not->toHaveKey('images');
});

it('deletes images by age, also in an open thread', function () {
    $url = resultWith($this->thread, [imagePart()])['images'][0]['url'];

    $this->travel(13)->days();
    $this->artisan('yak:prune-step-images')->assertSuccessful();
    $this->actingAs($this->owner)->get($url)->assertOk();

    $this->travel(2)->days();
    $this->artisan('yak:prune-step-images')->expectsOutputToContain('Pruned 1 image')->assertSuccessful();
    $this->actingAs($this->owner)->get($url)->assertNotFound();
    expect(Storage::disk('artifacts')->directories(StepImages::DIRECTORY))->toBe([]);
});
