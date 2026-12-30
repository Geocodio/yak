<?php

use App\Channels\GitHub\AppService;
use App\Enums\ThreadVisibility;
use App\Jobs\Ask\AnswerAskToolCallJob;
use App\Models\Artifact;
use App\Models\AskMessage;
use App\Models\AskPicture;
use App\Models\Connection;
use App\Models\Repository;
use App\Models\TaskAttachment;
use App\Models\Thread;
use App\Models\ThreadConnectionUse;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Ask\AskPictures;
use App\Services\Ask\AskTools;
use App\Services\Ask\PictureRefused;
use App\Services\Threads\ThreadAccountUnavailable;
use App\Services\Threads\ThreadStarter;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

require_once __DIR__ . '/../../Support/AskHelpers.php';

beforeEach(function (): void {
    askWorld();
    Storage::fake('artifacts');
    $this->person = User::factory()->create();
    $this->message = askYak($this->person, 'How do invoices go out?');
});

const ASK_DRAWING = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 640 260"><rect width="100" height="60" fill="var(--panel-2)"/><text x="10" y="30">Invoice</text></svg>';

function askPng(int $width = 40, int $height = 20): string
{
    $image = imagecreatetruecolor($width, $height);
    ob_start();
    imagepng($image);

    return (string) ob_get_clean();
}

/**
 * Lets Claude call show_picture and runs the queued job.
 *
 * @param  array<string, mixed>  $input
 * @return array<string, mixed>|null what Claude gets back
 */
function askForPicture(User $person, array $input): ?array
{
    $session = askSessionOf($person);
    $callId = 'p' . fake()->unique()->randomNumber(6);
    askClaudeSays($session, ['type' => 'yak.tool_call', 'call_id' => $callId, 'tool' => AskTools::SHOW_PICTURE, 'input' => $input]);
    $job = Queue::pushed(AnswerAskToolCallJob::class)->last();
    $queueJob = Mockery::mock(Job::class);
    $queueJob->shouldReceive('release')->andReturnNull();
    $job->setJob($queueJob);
    app()->call([$job, 'handle']);

    return collect(askCommandsTo($session, 'tool_result'))->firstWhere('call_id', $callId);
}

test('a drawing goes into the answer, encrypted, and only its person can open it', function (): void {
    $answer = askForPicture($this->person, ['title' => 'How [invoices] go out', 'svg' => ASK_DRAWING]);
    $picture = AskPicture::query()->sole();

    expect($answer['is_error'])->toBeFalse()
        ->and($answer['content'])->toContain("![How invoices go out](/ask/pictures/{$picture->id})")
        ->and($answer)->not->toHaveKey('image')
        ->and(DB::table('ask_pictures')->value('body'))->not->toContain('Invoice')
        ->and($this->message->refresh()->activity)->toBeNull();

    $this->actingAs($this->person)->get("/ask/pictures/{$picture->id}")->assertOk()
        ->assertHeader('Content-Type', 'image/svg+xml; charset=utf-8')
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertHeader('Content-Security-Policy', "default-src 'none'; style-src 'unsafe-inline'; sandbox")
        ->assertSee('Invoice');
    $this->getJson('/ask/messages')->assertJsonPath('messages.0.pictures', [['id' => $picture->id, 'title' => 'How invoices go out', 'isDrawing' => true, 'width' => 640, 'height' => 260]]);

    $this->actingAs(User::factory()->create()->forceFill(['is_admin' => true]))->get("/ask/pictures/{$picture->id}")->assertNotFound();
    $this->message->delete();
    expect(AskPicture::query()->count())->toBe(0);
});

test('a secret in a drawing or its title is not kept', function (): void {
    // The title loses its underscores anyway, so the rest of the token counts.
    $token = str_repeat('a1B2', 9);
    $secret = "ghp_{$token}";
    $answer = askForPicture($this->person, ['title' => "Key {$secret}", 'svg' => str_replace('Invoice', $secret, ASK_DRAWING)]);
    $picture = AskPicture::query()->sole();

    expect($picture->title)->toStartWith('Key ')->not->toContain($token)
        ->and($picture->body)->toContain('<text')->not->toContain($token)
        ->and($answer['content'])->not->toContain($token);
});

test('an answer gets at most eight pictures', function (): void {
    AskPicture::factory()->count(7)->create(['ask_message_id' => $this->message->id]);

    expect(askForPicture($this->person, ['title' => 'The eighth', 'svg' => ASK_DRAWING])['is_error'])->toBeFalse()
        ->and(askForPicture($this->person, ['title' => 'The ninth', 'svg' => ASK_DRAWING])['content'])->toContain('enough pictures')
        ->and($this->message->pictures()->count())->toBe(8);
});

test('what Yak does now says nothing about the picture', function (): void {
    askClaudeSays(askSessionOf($this->person), ['type' => 'assistant', 'message' => ['content' => [['type' => 'tool_use', 'id' => 't1', 'name' => 'mcp__yak__show_picture', 'input' => ['title' => 'Salaries of the team', 'svg' => ASK_DRAWING]]]]]);

    expect($this->message->refresh()->activity)->toBe('Drawing');
});

test('a drawing that could do harm or has no size is refused with a reason', function (string $svg, string $reason): void {
    $answer = askForPicture($this->person, ['title' => 'A', 'svg' => $svg]);

    expect($answer['is_error'])->toBeTrue()->and($answer['content'])->toContain($reason)->and(AskPicture::query()->count())->toBe(0);
})->with([
    'a script' => ['<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 1 1"><script>alert(1)</script></svg>', 'not valid'],
    'a picture from elsewhere' => ['<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 1 1"><image href="https://example.com/a.png"/></svg>', 'not valid'],
    'an animation' => ['<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 1 1"><rect><animate attributeName="x"/></rect></svg>', 'cannot have <animate>'],
    'no namespace' => ['<svg viewBox="0 0 1 1"/>', 'cannot have <svg>'],
    'no size' => ['<svg xmlns="http://www.w3.org/2000/svg"/>', 'needs a viewBox'],
    'too large' => [fn (): string => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 1 1">' . str_repeat('<g/>', 20_000) . '</svg>', 'too large'],
]);

describe('a screenshot', function (): void {
    test('from the private copy is made smaller, and Claude looks at it first', function (): void {
        $repository = Repository::factory()->create(['slug' => 'acme/widgets', 'sandbox_snapshot' => 'yak-tpl-widgets/v3', 'default_branch' => 'main']);
        $this->mock(AppService::class)->shouldReceive('getScopedInstallationToken')->andReturn('ghs_x')->shouldReceive('revokeInstallationToken');
        config(['yak.channels.github.installation_id' => 7]);
        askHost(['head -c' => askPng(3200, 1800)]);

        $answer = askForPicture($this->person, ['title' => 'The invoices page', 'repository' => $repository->slug, 'path' => '/tmp/page.png']);
        $picture = AskPicture::query()->sole();
        $seen = getimagesizefromstring((string) base64_decode($answer['image']['data']));

        expect([$picture->width, $picture->height])->toBe([1600, 900])
            ->and($picture->contents())->toStartWith('RIFF')
            ->and([$answer['image']['mimeType'], $seen[0]])->toBe(['image/webp', 1000]);
        $this->actingAs($this->person)->get("/ask/pictures/{$picture->id}")->assertOk()->assertHeader('Content-Type', 'image/webp');
    });

    test('of a very long page is made smaller until it fits', function (): void {
        [$picture, $seen] = app(AskPictures::class)->keepImage($this->message, 'A long page', askPng(1000, 20_000));

        expect($picture->height)->toBe(16_383)->and($picture->width)->toBe(819)->and($picture->contents())->toStartWith('RIFF')
            ->and(getimagesizefromstring($seen)[1])->toBe(8_000);
    });

    test('from a phone is turned upright', function (int $orientation, string $corner): void {
        // Stored with a white top left corner: `$corner` is where a viewer shows it.
        $photo = imagecreatetruecolor(80, 40);
        imagefilledrectangle($photo, 0, 0, 39, 19, (int) imagecolorallocate($photo, 255, 255, 255));
        ob_start();
        imagejpeg($photo, null, 95);
        $exif = "Exif\0\0MM\0\x2a" . pack('NnnnNnnN', 8, 1, 0x0112, 3, 1, $orientation, 0, 0);
        $jpeg = substr_replace((string) ob_get_clean(), "\xff\xe1" . pack('n', strlen($exif) + 2) . $exif, 2, 0);

        $seen = imagecreatefromstring(app(AskPictures::class)->forClaude($jpeg));
        [$width, $height] = [imagesx($seen), imagesy($seen)];
        $isWhite = fn (float $x, float $y): bool => (imagecolorat($seen, (int) ($width * $x), (int) ($height * $y)) & 0xFF) > 200;
        $white = array_keys(array_filter(['top left' => $isWhite(.25, .25), 'top right' => $isWhite(.75, .25), 'bottom left' => $isWhite(.25, .75), 'bottom right' => $isWhite(.75, .75)]));

        expect([$width, $height])->toBe($orientation >= 5 ? [40, 80] : [80, 40])->and($white)->toBe([$corner]);
    })->with([[1, 'top left'], [2, 'top right'], [3, 'bottom right'], [4, 'bottom left'], [5, 'top left'], [6, 'top right'], [7, 'bottom right'], [8, 'bottom left']]);

    test('with too many pixels is refused before it is unpacked', function (): void {
        // Only the head of a PNG: unpacking it would give another reason.
        $huge = "\x89PNG\r\n\x1a\n" . pack('N', 13) . 'IHDR' . pack('NN', 5001, 5000) . "\x08\x02\0\0\0" . pack('N', 0);

        expect(fn () => app(AskPictures::class)->keepImage($this->message, 'Huge', $huge))->toThrow(PictureRefused::class, 'of a normal size');
    });

    test('that is no image, or from a repository the person cannot open, is refused', function (): void {
        $repository = Repository::factory()->create(['slug' => 'acme/widgets', 'sandbox_snapshot' => 'yak-tpl-widgets/v3', 'default_branch' => 'main']);
        $this->mock(AppService::class)->shouldReceive('getScopedInstallationToken')->andReturn('ghs_x')->shouldReceive('revokeInstallationToken');
        config(['yak.channels.github.installation_id' => 7]);
        askHost(['head -c' => 'APP_KEY=secret']);

        expect(askForPicture($this->person, ['title' => 'A', 'repository' => $repository->slug, 'path' => '.env'])['content'])->toContain('not a PNG')
            ->and(askForPicture($this->person, ['title' => 'A', 'repository' => 'acme/other', 'path' => 'a.png'])['content'])->toContain('must be one the person can open')
            ->and(askForPicture($this->person, ['title' => 'A'])['is_error'])->toBeTrue()
            ->and(AskPicture::query()->count())->toBe(0);
    });

    test('of a thread is listed with the thread and shown, but not of a thread the person cannot read', function (ThreadVisibility $visibility, bool $mayRead): void {
        $thread = Thread::factory()->create(['visibility' => $visibility, 'created_by_user_id' => User::factory()]);
        $use = ThreadConnectionUse::factory()->create(['root_thread_id' => $thread->id, 'connection_id' => Connection::factory()->sensitive()->create()->id]);
        $task = YakTask::factory()->create(['thread_id' => $thread->id]);
        Storage::disk('artifacts')->put('shot.png', askPng());
        $shot = Artifact::factory()->create(['yak_task_id' => $task->id, 'type' => 'screenshot', 'role' => 'screenshot', 'caption' => 'The new invoices page', 'filename' => 'shot.png', 'disk_path' => 'shot.png']);
        Artifact::factory()->create(['yak_task_id' => $task->id, 'type' => 'screenshot', 'role' => 'still', 'caption' => 'A frame of the video', 'filename' => 'still.png', 'disk_path' => 'shot.png']);

        askClaudeSays(askSessionOf($this->person), ['type' => 'yak.tool_call', 'call_id' => 'read', 'tool' => 'read_thread', 'input' => ['thread' => $thread->public_id]]);
        $read = askCommandsTo(askSessionOf($this->person), 'tool_result')[0]['content'];
        expect(str_contains($read, "{$shot->id} | The new invoices page"))->toBe($mayRead)->and($read)->not->toContain('A frame of the video');

        // Only the picture itself counts here, not the read before it.
        $this->message->refresh()->update(['sensitive_connection_ids' => null]);
        $answer = askForPicture($this->person, ['title' => 'The invoices page', 'screenshot' => $shot->id]);
        expect($this->message->refresh()->sensitive_connection_ids)->toBe($mayRead ? [$use->connection_id] : null);
        expect($answer['is_error'])->toBe(! $mayRead)->and(AskPicture::query()->count())->toBe($mayRead ? 1 : 0);
    })->with(['a team thread' => [ThreadVisibility::Team, true], 'a private thread of somebody else' => [ThreadVisibility::Private, false]]);
});

test('ticked pictures become files of the thread, and no picture of somebody else goes along', function (): void {
    Repository::factory()->create(['slug' => 'acme/app', 'is_default' => true]);
    $shot = AskPicture::factory()->create(['ask_message_id' => $this->message->id, 'title' => 'The page']);
    $drawing = AskPicture::factory()->drawing()->create(['ask_message_id' => $this->message->id, 'title' => 'How it works']);
    $other = AskPicture::factory()->create();

    $this->actingAs($this->person)->post('/ask/threads', [
        'send_key' => (string) Str::uuid(), 'message_id' => $this->message->id, 'title' => 'Fix it', 'repo' => 'acme/app', 'mode' => 'fix', 'visibility' => 'private',
        'description' => "Fix it\n\n- [Image #1] The page\n- [Image #2] How it works", 'pictures' => [$shot->id, $drawing->id, $other->id],
        'drawings' => [$drawing->id => UploadedFile::fake()->image('drawing.png', 1280, 520)],
    ], ['Accept' => 'application/json'])->assertCreated();

    $thread = Thread::query()->sole();
    expect($thread->visibility)->toBe(ThreadVisibility::Private)
        ->and(TaskAttachment::query()->withoutGlobalScopes()->where('yak_task_id', $thread->tasks()->sole()->id)->orderBy('id')->get(['reference', 'original_name', 'mime_type'])->toArray())->toBe([
            ['reference' => 'Image #1', 'original_name' => 'the-page.webp', 'mime_type' => 'image/webp'],
            ['reference' => 'Image #2', 'original_name' => 'how-it-works.png', 'mime_type' => 'image/png'],
        ]);
});

test('a picture of an answer with sensitive data makes the thread of another answer private', function (): void {
    Repository::factory()->create(['slug' => 'acme/app']);
    $connection = Connection::factory()->sensitive()->create();
    $source = AskMessage::factory()->answered()->create(['user_id' => $this->person->id, 'sensitive_connection_ids' => [$connection->id]]);
    $picture = AskPicture::factory()->create(['ask_message_id' => $source->id]);
    $other = AskMessage::factory()->answered()->create(['user_id' => $this->person->id]);

    $this->actingAs($this->person)->postJson('/ask/threads', ['send_key' => (string) Str::uuid(), 'message_id' => $other->id, 'title' => 'Fix it', 'repo' => 'acme/app', 'mode' => 'fix', 'visibility' => 'team', 'description' => 'Fix it', 'pictures' => [$picture->id]])->assertCreated();

    expect(Thread::query()->sole()->visibility)->toBe(ThreadVisibility::Private)
        ->and(ThreadConnectionUse::query()->sole()->connection_id)->toBe($connection->id);
});

test('a thread that does not start keeps no file', function (): void {
    $picture = AskPicture::factory()->create(['ask_message_id' => $this->message->id]);
    Repository::factory()->create(['slug' => 'acme/app']);
    $this->mock(ThreadStarter::class)->shouldReceive('start')->andThrow(new ThreadAccountUnavailable('No account.'));

    $this->actingAs($this->person)->postJson('/ask/threads', ['send_key' => (string) Str::uuid(), 'message_id' => $this->message->id, 'title' => 'Fix it', 'repo' => 'acme/app', 'mode' => 'fix', 'description' => 'Fix it', 'pictures' => [$picture->id]])->assertUnprocessable();

    expect(TaskAttachment::query()->withoutGlobalScopes()->count())->toBe(0);
});

test('a question asked on a thread knows the repository of that thread', function (): void {
    $thread = Thread::factory()->create(['repo' => 'acme/app', 'created_by_user_id' => $this->person->id]);
    $hidden = Thread::factory()->create(['repo' => 'acme/secret', 'visibility' => ThreadVisibility::Private, 'created_by_user_id' => User::factory()]);
    $this->message->update(['page_path' => "/threads/{$thread->public_id}?panel=files"]);
    AskMessage::factory()->answered()->create(['user_id' => $this->person->id, 'page_path' => "/threads/{$hidden->public_id}"]);

    $this->actingAs($this->person)->getJson('/ask/messages')->assertJsonPath('messages.0.pageRepository', 'acme/app')->assertJsonPath('messages.1.pageRepository', null);
});

test('Claude is told when a picture helps', function (): void {
    expect(askCommandsTo(askSessionOf($this->person), 'start_runner')[0]['start']['appendSystemPrompt'])->toContain('Show, and do not only tell.')->toContain('agent-browser screenshot');
});
