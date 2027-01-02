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
use App\Services\Ask\PictureRefused;
use App\Services\Threads\ThreadAccountUnavailable;
use App\Services\Threads\ThreadStarter;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

require_once __DIR__ . '/../../Support/AskHelpers.php';

beforeEach(function (): void {
    askWorld();
    Storage::fake('artifacts');
    $this->person = User::factory()->create();
    $this->actingAs($this->person);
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
 * Lets Claude call a tool that takes a job, runs the job and returns what Claude gets back.
 *
 * @param  array<string, mixed>  $input
 * @return array<string, mixed>|null
 */
function askToolAnswer(User $person, string $tool, array $input): ?array
{
    $session = askSessionOf($person);
    $callId = (string) Str::uuid();
    askClaudeSays($session, ['type' => 'yak.tool_call', 'call_id' => $callId, 'tool' => $tool, 'input' => $input]);
    $job = Queue::pushed(AnswerAskToolCallJob::class)->last();
    $queueJob = Mockery::mock(Job::class);
    $queueJob->shouldReceive('release')->andReturnNull();
    $job->setJob($queueJob);
    app()->call([$job, 'handle']);

    return collect(askCommandsTo($session, 'tool_result'))->firstWhere('call_id', $callId);
}

test('a drawing goes into the answer, encrypted, and only its person can open it', function (): void {
    $message = askYak($this->person);
    $answer = askToolAnswer($this->person, 'show_picture', ['title' => 'How [invoices] go out', 'svg' => ASK_DRAWING]);
    $picture = AskPicture::query()->sole();

    expect($answer['is_error'])->toBeFalse()
        ->and($answer['content'])->toContain("![How invoices go out](/ask/pictures/{$picture->id})")
        ->and($answer)->not->toHaveKey('image')
        ->and(DB::table('ask_pictures')->value('body'))->not->toContain('Invoice');
    $this->get("/ask/pictures/{$picture->id}")->assertOk()
        ->assertHeader('Content-Type', 'image/svg+xml; charset=utf-8')
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('Content-Security-Policy', "default-src 'none'; style-src 'unsafe-inline'; sandbox")
        ->assertSee('Invoice');
    $this->getJson('/ask/messages')->assertJsonPath('messages.0.pictures', [['id' => $picture->id, 'title' => 'How invoices go out', 'isDrawing' => true, 'width' => 640, 'height' => 260]]);

    $admin = User::factory()->create();
    $admin->forceFill(['is_admin' => true])->save();
    $this->actingAs($admin)->get("/ask/pictures/{$picture->id}")->assertNotFound();
    $message->delete();
    expect(AskPicture::query()->count())->toBe(0);
});

test('a secret in a drawing or its title is not kept, and an answer gets at most eight pictures', function (): void {
    $message = askYak($this->person);
    // The title loses its underscores anyway, so the rest of the token counts.
    $token = str_repeat('a1B2', 9);
    AskPicture::factory()->count(7)->create(['ask_message_id' => $message->id]);

    $eighth = askToolAnswer($this->person, 'show_picture', ['title' => "Key ghp_{$token}", 'svg' => str_replace('Invoice', "ghp_{$token}", ASK_DRAWING)]);
    $picture = AskPicture::query()->latest('id')->first();

    expect($picture->title)->toStartWith('Key ')->not->toContain($token)
        ->and($picture->body)->toContain('<text')->not->toContain($token)
        ->and($eighth['content'])->not->toContain($token)
        ->and(askToolAnswer($this->person, 'show_picture', ['title' => 'The ninth', 'svg' => ASK_DRAWING])['content'])->toContain('enough pictures')
        ->and($message->pictures()->count())->toBe(8);
});

test('a drawing that could do harm or has no size is refused with a reason', function (): void {
    $message = AskMessage::factory()->create(['user_id' => $this->person->id]);
    $svg = fn (string $inside, string $box = 'viewBox="0 0 1 1"'): string => "<svg xmlns=\"http://www.w3.org/2000/svg\" {$box}>{$inside}</svg>";

    foreach ([
        'not valid' => [$svg('<script>alert(1)</script>'), $svg('<image href="https://example.com/a.png"/>')],
        'cannot have <animate>' => [$svg('<rect><animate attributeName="x"/></rect>')],
        'cannot have <svg>' => ['<svg viewBox="0 0 1 1"/>'],
        'needs a viewBox' => [$svg('', ''), $svg('', 'viewBox="0 0 0 1"'), $svg('', 'viewBox="0 0 1 0"')],
        'too large' => [$svg(str_repeat('<g/>', 20_000))],
    ] as $reason => $drawings) {
        foreach ($drawings as $drawing) {
            expect(fn () => app(AskPictures::class)->keepDrawing($message, 'A', $drawing))->toThrow(PictureRefused::class, $reason);
        }
    }

    expect(AskPicture::query()->count())->toBe(0)
        ->and(app(AskPictures::class)->keepDrawing($message, '[]', '<?xml version="1.0"?>' . $svg('<g/>'))->title)->toBe('Picture');
});

test('a file of the private copy is made smaller, and Claude looks at it first', function (): void {
    $repository = Repository::factory()->create(['slug' => 'acme/widgets', 'sandbox_snapshot' => 'yak-tpl-widgets/v3', 'default_branch' => 'main']);
    $this->mock(AppService::class)->shouldReceive('getScopedInstallationToken')->andReturn('ghs_x')->shouldReceive('revokeInstallationToken');
    config(['yak.channels.github.installation_id' => 7]);
    askHost(['head -c 12000001 -- /tmp/page.png' => askPng(3200, 1800), 'head -c 12000001 -- .env' => 'APP_KEY=secret']);
    askYak($this->person);

    $answer = askToolAnswer($this->person, 'show_picture', ['title' => 'The invoices page', 'repository' => $repository->slug, 'path' => '/tmp/page.png']);
    expect($this->person->askMessages()->latest('id')->first()->repository_ids)->toBe([$repository->id]);
    $picture = AskPicture::query()->sole();
    $seen = getimagesizefromstring((string) base64_decode($answer['image']['data']));

    expect([$picture->width, $picture->height])->toBe([1600, 900])
        ->and($picture->contents())->toStartWith('RIFF')
        ->and([$answer['image']['mimeType'], $seen[0]])->toBe(['image/webp', 1000]);
    $this->get("/ask/pictures/{$picture->id}")->assertOk()->assertHeader('Content-Type', 'image/webp');
    Process::assertRan(fn ($process): bool => str_contains(askCommand($process), 'setpriv --reuid=1001 --regid=1001 --init-groups -- timeout --kill-after=5 30 head -c'));

    expect(askToolAnswer($this->person, 'show_picture', ['title' => 'A', 'repository' => $repository->slug, 'path' => '.env'])['content'])->toContain('not a PNG')
        ->and(askToolAnswer($this->person, 'show_picture', ['title' => 'A'])['is_error'])->toBeTrue()
        ->and(AskPicture::query()->count())->toBe(1);
});

test('a very tall image is made smaller until it fits, also for Claude', function (): void {
    $message = AskMessage::factory()->create(['user_id' => $this->person->id]);

    [$picture, $seen] = app(AskPictures::class)->keepImage($message, 'A long page', askPng(100, 20_000));

    expect([$picture->width, $picture->height])->toBe([81, 16_383])->and(getimagesizefromstring($seen)[1])->toBe(8_000);
});

test('a photo from a phone is turned upright', function (): void {
    // Stored with a white top left corner: the value is where a viewer shows it.
    foreach ([1 => 'top left', 2 => 'top right', 3 => 'bottom right', 4 => 'bottom left', 5 => 'top left', 6 => 'top right', 7 => 'bottom right', 8 => 'bottom left'] as $orientation => $corner) {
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

        expect([$width, $height, $white])->toBe([...($orientation >= 5 ? [40, 80] : [80, 40]), [$corner]], "orientation {$orientation}");
    }
});

test('an image with too many pixels is refused before it is unpacked', function (): void {
    // Only the head of a PNG: unpacking it would give another reason.
    $huge = "\x89PNG\r\n\x1a\n" . pack('N', 13) . 'IHDR' . pack('NN', 5001, 5000) . "\x08\x02\0\0\0" . pack('N', 0);

    expect(fn () => app(AskPictures::class)->forClaude($huge))->toThrow(PictureRefused::class, 'of a normal size');
});

test('a screenshot of a thread is listed and shown, but not of a thread the person cannot read', function (ThreadVisibility $visibility, bool $mayRead): void {
    $message = askYak($this->person);
    $repository = Repository::factory()->create();
    $thread = Thread::factory()->create(['repo' => $repository->slug, 'visibility' => $visibility, 'created_by_user_id' => User::factory()]);
    $use = ThreadConnectionUse::factory()->create(['root_thread_id' => $thread->id, 'connection_id' => Connection::factory()->sensitive()->create()->id]);
    $task = YakTask::factory()->create(['thread_id' => $thread->id]);
    Storage::disk('artifacts')->put('shot.png', askPng());
    $shot = Artifact::factory()->create(['yak_task_id' => $task->id, 'type' => 'screenshot', 'role' => 'screenshot', 'caption' => 'The new invoices page', 'filename' => 'shot.png', 'disk_path' => 'shot.png']);
    $still = Artifact::factory()->create(['yak_task_id' => $task->id, 'type' => 'screenshot', 'role' => 'still', 'caption' => 'A frame of the video', 'filename' => 'still.png', 'disk_path' => 'shot.png']);

    askClaudeSays(askSessionOf($this->person), ['type' => 'yak.tool_call', 'call_id' => 'read', 'tool' => 'read_thread', 'input' => ['thread' => $thread->public_id]]);
    $read = askCommandsTo(askSessionOf($this->person), 'tool_result')[0]['content'];
    expect(str_contains($read, "{$shot->id} | The new invoices page"))->toBe($mayRead)->and($read)->not->toContain('A frame of the video');

    // Only the picture itself counts here, not the read before it.
    $message->refresh()->update(['sensitive_connection_ids' => null, 'repository_ids' => null]);
    expect(askToolAnswer($this->person, 'show_picture', ['title' => 'A', 'screenshot' => $still->id])['is_error'])->toBeTrue();
    $answer = askToolAnswer($this->person, 'show_picture', ['title' => 'The invoices page', 'screenshot' => $shot->id]);

    expect($message->refresh()->sensitive_connection_ids)->toBe($mayRead ? [$use->connection_id] : null)
        ->and($message->repository_ids)->toBe($mayRead ? [$repository->id] : null)
        ->and($answer['is_error'])->toBe(! $mayRead)
        ->and(AskPicture::query()->count())->toBe($mayRead ? 1 : 0);

    Storage::disk('artifacts')->delete('shot.png');
    expect(askToolAnswer($this->person, 'show_picture', ['title' => 'A', 'screenshot' => $shot->id])['is_error'])->toBeTrue();
})->with(['a team thread' => [ThreadVisibility::Team, true], 'a private thread of somebody else' => [ThreadVisibility::Private, false]]);

test('ticked pictures become files of the thread, private with their data, and no picture of somebody else goes along', function (): void {
    Repository::factory()->create(['slug' => 'acme/app']);
    $connection = Connection::factory()->sensitive()->create();
    $source = AskMessage::factory()->answered()->create(['user_id' => $this->person->id, 'sensitive_connection_ids' => [$connection->id]]);
    $message = AskMessage::factory()->answered()->create(['user_id' => $this->person->id]);
    $shot = AskPicture::factory()->create(['ask_message_id' => $source->id, 'title' => 'The page']);
    $drawing = AskPicture::factory()->drawing()->create(['ask_message_id' => $source->id, 'title' => 'How it works']);
    $other = AskPicture::factory()->create(['ask_message_id' => AskMessage::factory()->answered()->state(['sensitive_connection_ids' => [Connection::factory()->sensitive()->create()->id]])]);

    $this->post('/ask/threads', [
        'send_key' => (string) Str::uuid(), 'message_id' => $message->id, 'title' => 'Fix it', 'repo' => 'acme/app', 'mode' => 'fix', 'visibility' => 'team',
        'description' => "Fix it\n\n- [Image #1] The page\n- [Image #2] How it works", 'pictures' => [$shot->id, $drawing->id, $other->id],
        'drawings' => [$drawing->id => UploadedFile::fake()->image('drawing.png', 20, 10)],
    ], ['Accept' => 'application/json'])->assertCreated();

    $thread = Thread::query()->sole();
    expect($thread->visibility)->toBe(ThreadVisibility::Private)
        ->and(ThreadConnectionUse::query()->sole()->connection_id)->toBe($connection->id)
        ->and(TaskAttachment::query()->withoutGlobalScopes()->where('yak_task_id', $thread->tasks()->sole()->id)->orderBy('id')->get(['reference', 'original_name', 'mime_type'])->toArray())->toBe([
            ['reference' => 'Image #1', 'original_name' => 'the-page.webp', 'mime_type' => 'image/webp'],
            ['reference' => 'Image #2', 'original_name' => 'how-it-works.png', 'mime_type' => 'image/png'],
        ]);
});

test('a drawing that the page did not paint goes along as it is, and a thread that does not start keeps no file', function (): void {
    Repository::factory()->create(['slug' => 'acme/app']);
    $message = AskMessage::factory()->answered()->create(['user_id' => $this->person->id]);
    $drawing = AskPicture::factory()->drawing()->create(['ask_message_id' => $message->id]);
    $body = fn (): array => ['send_key' => (string) Str::uuid(), 'message_id' => $message->id, 'title' => 'Fix it', 'repo' => 'acme/app', 'mode' => 'fix', 'description' => 'Fix it', 'pictures' => [$drawing->id], 'picture_refs' => ['Image #3']];

    $this->postJson('/ask/threads', $body())->assertCreated();
    expect(TaskAttachment::query()->withoutGlobalScopes()->sole())->original_name->toBe('how-invoices-go-out.svg')->mime_type->toBe('image/svg+xml')->reference->toBe('Image #3');

    $message->update(['thread_id' => null]);
    $this->mock(ThreadStarter::class)->shouldReceive('start')->andThrow(new ThreadAccountUnavailable('No account.'));
    $this->postJson('/ask/threads', $body())->assertUnprocessable();
    expect(TaskAttachment::query()->withoutGlobalScopes()->count())->toBe(1);
});

test('a question takes files, Claude hears of them, and the page shows them', function (): void {
    $question = ['question' => 'What is [Image #1]? See [File #2]', 'send_key' => (string) Str::uuid(), 'attachment_refs' => ['Image #1', 'File #2'], 'attachments' => [UploadedFile::fake()->image('Login page.png'), UploadedFile::fake()->createWithContent('app.log', 'boom')]];
    $this->post('/ask/messages', $question)->assertCreated()
        ->assertJsonPath('message.attachments.0.name', 'login-page.png')->assertJsonPath('message.attachments.0.previewKind', 'image')->assertJsonPath('message.attachments.1.reference', 'File #2');
    // The answer of the first try got lost.
    $this->post('/ask/messages', $question)->assertCreated();
    expect(TaskAttachment::query()->count())->toBe(2);

    askHandOver($this->person);
    [$image, $log] = TaskAttachment::query()->oldest('id')->get();
    $first = askSessionOf($this->person);
    expect(askCommandsTo($first, 'turn')[0]['text'])
        ->toContain("- [Image #1] file {$image->id}: login-page.png (image/png")->toContain("- [File #2] file {$log->id}: app.log")->toContain('What is [Image #1]?');

    // A later session still knows their numbers.
    askClaudeSays($first, askClaudeAnswers('A login page.'));
    $first->refresh()->update(['last_used_at' => now()->subHour()]);
    askYak($this->person, 'And now?');
    expect(askCommandsTo(askSessionOf($this->person), 'turn')[0]['text'])->toContain('(With files, for open_attachment:')->toContain("file {$log->id}: app.log");
});

test('too many or too large files are refused, and nothing is asked', function (): void {
    config(['yak.attachments.max_files' => 1, 'yak.attachments.max_file_kb' => 10]);

    $this->postJson('/ask/messages', ['question' => 'A?', 'attachments' => [UploadedFile::fake()->create('a.txt', 11)]])->assertJsonValidationErrors('attachments.0');
    $this->postJson('/ask/messages', ['question' => 'A?', 'attachments' => [UploadedFile::fake()->create('a.txt', 1), UploadedFile::fake()->create('b.txt', 1)]])->assertJsonValidationErrors('attachments');
    expect(AskMessage::query()->count())->toBe(0)->and(TaskAttachment::query()->count())->toBe(0);
});

test('nobody else opens a file, also with its link or through Claude, and no shared browser keeps it', function (): void {
    $message = askYak($this->person);
    $file = TaskAttachment::factory()->ofQuestion($message, 'zanzibar')->file('notes.txt')->create();

    $this->get($file->url())->assertOk()->assertHeader('Cache-Control', 'no-store, private');
    $admin = User::factory()->create();
    $admin->forceFill(['is_admin' => true])->save();
    $this->actingAs($admin)->get($file->url())->assertNotFound();

    $other = User::factory()->create();
    askYak($other, 'Mine?');
    expect(askToolAnswer($other, 'open_attachment', ['file' => $file->id]))->is_error->toBeTrue()->content->not->toContain('zanzibar');
});

test('a question that is asked again keeps its files, and a deleted one loses them with the file on the disk', function (): void {
    $message = AskMessage::factory()->create(['user_id' => $this->person->id, 'state' => 'failed']);
    $file = TaskAttachment::factory()->ofQuestion($message, 'x')->create();

    $again = $this->postJson('/ask/messages', ['question' => 'Again?', 'instead_of' => $message->id])->assertCreated()->json('message');
    expect($again['attachments'][0]['id'])->toBe($file->id);
    $this->artisan('model:prune', ['--model' => [TaskAttachment::class]]);
    expect($file->fresh())->not->toBeNull();

    AskMessage::query()->delete();
    $this->get($file->fresh()->url())->assertNotFound();
    $this->artisan('model:prune', ['--model' => [TaskAttachment::class]]);
    expect($file->fresh())->toBeNull();
    Storage::disk('artifacts')->assertMissing($file->disk_path);
});

test('Claude sees an image made smaller, reads long text in parts, and reads a PDF', function (): void {
    $message = askYak($this->person);
    $file = fn (string $name, string $type, string $contents): int => TaskAttachment::factory()->ofQuestion($message, $contents)->file($name, $type)->create()->id;
    askHost(['pdftotext' => "Total 41\n\f\f", 'pdftoppm -png -scale-to 1568 -f 1 -l 1' => Process::result(askPng(100, 140))]);
    $image = $file('a.png', 'image/png', askPng(3136, 1000));
    $log = $file('app.log', 'application/octet-stream', str_repeat('a', 30_000) . 'the end');
    $pdf = $file('report.pdf', 'application/pdf', '%PDF');

    $seen = askToolAnswer($this->person, 'open_attachment', ['file' => $image]);
    expect(array_slice((array) getimagesizefromstring((string) base64_decode($seen['image']['data'])), 0, 2))->toBe([1568, 500])->and($seen['is_error'])->toBeFalse()
        ->and(askToolAnswer($this->person, 'open_attachment', ['file' => $log])['content'])->toContain('part 1 of 2')->not->toContain('the end')
        ->and(askToolAnswer($this->person, 'open_attachment', ['file' => $log, 'part' => 2])['content'])->toContain('part 2 of 2')->toContain('the end')
        ->and(askToolAnswer($this->person, 'open_attachment', ['file' => $log, 'part' => 3]))->is_error->toBeTrue()->content->toContain('2 part(s)')
        ->and(askToolAnswer($this->person, 'open_attachment', ['file' => $pdf])['content'])->toContain("[Page 1]\nTotal 41\n\n[Page 2]\nNo text on this page.")
        ->and(askToolAnswer($this->person, 'open_attachment', ['file' => $pdf, 'page' => 1]))->toHaveKey('image');
});

test('Claude hears why a file cannot be opened', function (): void {
    $message = askYak($this->person);
    askHost(['pdftotext' => Process::result(exitCode: 1)]);

    foreach ([['a.zip', 'application/zip', 'PK', 'only images, PDFs and text'], ['a.png', 'image/png', 'no image', 'not a PNG'], ['a.pdf', 'application/pdf', '%PDF', 'locked with a password']] as [$name, $type, $contents, $reason]) {
        $id = TaskAttachment::factory()->ofQuestion($message, $contents)->file($name, $type)->create()->id;
        expect(askToolAnswer($this->person, 'open_attachment', ['file' => $id]))->is_error->toBeTrue()->content->toContain($reason);
    }

    $gone = TaskAttachment::factory()->ofQuestion($message, 'x')->file('gone.txt')->create();
    Storage::disk('artifacts')->delete($gone->disk_path);
    expect(askToolAnswer($this->person, 'open_attachment', ['file' => $gone->id])['content'])->toContain('gone.txt is gone');
});

test('a prepared thread names only files of the conversation', function (): void {
    $message = askYak($this->person);
    $id = TaskAttachment::factory()->ofQuestion($message, 'x')->create()->id;
    $foreign = TaskAttachment::factory()->ofQuestion(AskMessage::factory()->create(), 'x')->create()->id;
    $session = askSessionOf($this->person);
    $prepare = fn (string $callId, array $files) => askClaudeSays($session, ['type' => 'yak.tool_call', 'call_id' => $callId, 'tool' => 'prepare_thread', 'input' => ['title' => 'Fix it', 'description' => 'As in a.png', 'kind' => 'fix', 'files' => $files]]);

    $prepare('c1', [$foreign]);
    expect(askCommandsTo($session, 'tool_result')[0])->is_error->toBeTrue()->and($message->refresh()->thread_draft)->toBeNull();
    $prepare('c2', [$id]);
    expect($message->refresh()->thread_draft['files'])->toBe([$id]);
    $this->getJson('/ask/messages')->assertJsonPath('messages.0.threadDraft.files', [$id]);
});

test('a thread gets copies of the chosen files and the files of work that was never a question', function (): void {
    Repository::factory()->create(['slug' => 'acme/app']);
    $message = AskMessage::factory()->answered('Yes.')->create(['user_id' => $this->person->id]);
    $file = TaskAttachment::factory()->ofQuestion($message, 'pixels')->create(['original_name' => 'a.png', 'reference' => 'Image #4']);
    $foreign = TaskAttachment::factory()->ofQuestion(AskMessage::factory()->answered()->create(), 'other')->create();
    $thread = ['title' => 'Fix it', 'repo' => 'acme/app', 'mode' => 'fix', 'description' => 'Fix it, see [Image #1]'];

    $this->postJson('/ask/threads', [...$thread, 'send_key' => (string) Str::uuid(), 'message_id' => $message->id, 'files' => [$foreign->id]])->assertJsonValidationErrors('files');
    expect(Thread::query()->count())->toBe(0);

    $this->postJson('/ask/threads', [...$thread, 'send_key' => (string) Str::uuid(), 'message_id' => $message->id, 'files' => [$file->id], 'file_refs' => ['Image #1']])->assertCreated();
    $copy = TaskAttachment::query()->whereNotNull('yak_task_id')->sole();
    expect($copy)->reference->toBe('Image #1')->original_name->toBe('a.png')->context->toBe(TaskAttachment::CONTEXT_REQUEST)
        ->and(Storage::disk('artifacts')->get($copy->disk_path))->toBe('pixels')->and($file->fresh()->ask_message_id)->toBe($message->id);

    $this->post('/ask/threads', [...$thread, 'send_key' => (string) Str::uuid(), 'attachment_refs' => ['Image #1'], 'attachments' => [UploadedFile::fake()->image('b.png')]])->assertCreated();
    expect(TaskAttachment::query()->whereNotNull('yak_task_id')->latest('id')->first())->original_name->toBe('b.png')->reference->toBe('Image #1');
});
