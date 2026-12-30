<?php

use App\Jobs\Ask\AnswerAskToolCallJob;
use App\Models\AskMessage;
use App\Models\Repository;
use App\Models\TaskAttachment;
use App\Models\Thread;
use App\Models\User;
use App\Services\Ask\AskTools;
use Illuminate\Http\UploadedFile;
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

/**
 * @param  array<string, mixed>  $input
 * @return array<string, mixed>|null what Claude gets back
 */
function askToOpen(User $person, array $input): ?array
{
    $session = askSessionOf($person);
    $callId = 'f' . fake()->unique()->randomNumber(6);
    askClaudeSays($session, ['type' => 'yak.tool_call', 'call_id' => $callId, 'tool' => AskTools::OPEN_ATTACHMENT, 'input' => $input]);
    app()->call([Queue::pushed(AnswerAskToolCallJob::class)->last(), 'handle']);

    return collect(askCommandsTo($session, 'tool_result'))->firstWhere('call_id', $callId);
}

test('a question takes files, Claude hears of them, and the page shows them', function (): void {
    $key = (string) Str::uuid();
    $question = ['question' => 'What is [Image #1]? See [File #2]', 'send_key' => $key, 'attachment_refs' => ['Image #1', 'File #2'], 'attachments' => [UploadedFile::fake()->image('Login page.png'), UploadedFile::fake()->createWithContent('app.log', 'boom')]];
    $this->post('/ask/messages', $question)->assertCreated()
        ->assertJsonPath('message.attachments.0.name', 'login-page.png')->assertJsonPath('message.attachments.0.previewKind', 'image')->assertJsonPath('message.attachments.1.reference', 'File #2');
    // The answer of the first try got lost.
    $this->post('/ask/messages', $question)->assertCreated();
    expect(TaskAttachment::query()->count())->toBe(2);

    askHandOver($this->person);
    [$image, $log] = TaskAttachment::query()->oldest('id')->get();
    expect(askCommandsTo(askSessionOf($this->person), 'turn')[0]['text'])
        ->toContain("- [Image #1] file {$image->id}: login-page.png (image/png")->toContain("- [File #2] file {$log->id}: app.log")->toContain('What is [Image #1]?');
});

test('too many or too large files are refused, and nothing is asked', function (): void {
    config(['yak.attachments.max_files' => 1, 'yak.attachments.max_file_kb' => 10]);

    $this->postJson('/ask/messages', ['question' => 'A?', 'attachments' => [UploadedFile::fake()->create('a.txt', 11)]])->assertJsonValidationErrors('attachments.0');
    $this->postJson('/ask/messages', ['question' => 'A?', 'attachments' => [UploadedFile::fake()->create('a.txt', 1), UploadedFile::fake()->create('b.txt', 1)]])->assertJsonValidationErrors('attachments');
    expect(AskMessage::query()->count())->toBe(0)->and(TaskAttachment::query()->count())->toBe(0);
});

test('nobody else opens a file, also with its link, and it is not kept in a shared browser', function (): void {
    $message = askYak($this->person);
    $file = TaskAttachment::factory()->ofQuestion($message, 'zanzibar')->file('notes.txt')->create();

    $this->get($file->url())->assertOk()->assertHeader('Cache-Control', 'no-store, private');
    $this->actingAs(User::factory()->create()->forceFill(['is_admin' => true]))->get($file->url())->assertNotFound();

    $other = User::factory()->create();
    askYak($other, 'Mine?');
    expect(askToOpen($other, ['file' => $file->id]))->is_error->toBeTrue()->content->not->toContain('zanzibar');
});

test('a question that is asked again keeps its files, and a deleted one loses them with its file on the disk', function (): void {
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

describe('Claude', function (): void {
    beforeEach(function (): void {
        $this->message = askYak($this->person);
        $this->file = fn (string $name, string $type, string $contents): int => TaskAttachment::factory()->ofQuestion($this->message, $contents)->file($name, $type)->create()->id;
    });

    test('sees an image, made smaller', function (): void {
        $answer = askToOpen($this->person, ['file' => ($this->file)('a.png', 'image/png', UploadedFile::fake()->image('a.png', 3136, 1000)->getContent())]);

        expect(array_slice((array) getimagesizefromstring((string) base64_decode($answer['image']['data'])), 0, 2))->toBe([1568, 500])->and($answer['is_error'])->toBeFalse();
    });

    test('reads long text in parts', function (): void {
        $id = ($this->file)('app.log', 'application/octet-stream', str_repeat('a', 30_000) . 'the end');

        expect(askToOpen($this->person, ['file' => $id])['content'])->toContain('part 1 of 2')->not->toContain('the end')
            ->and(askToOpen($this->person, ['file' => $id, 'part' => 2])['content'])->toContain('part 2 of 2')->toContain('the end')
            ->and(askToOpen($this->person, ['file' => $id, 'part' => 3]))->is_error->toBeTrue()->content->toContain('2 part(s)');
    });

    test('reads the text of a PDF and looks at one page', function (): void {
        askHost(['pdftotext' => "Total 41\n\f\f", 'pdftoppm' => Process::result(UploadedFile::fake()->image('p.png', 100, 140)->getContent())]);
        $id = ($this->file)('report.pdf', 'application/pdf', '%PDF');

        expect(askToOpen($this->person, ['file' => $id])['content'])->toContain("[Page 1]\nTotal 41\n\n[Page 2]\nNo text on this page.")
            ->and(askToOpen($this->person, ['file' => $id, 'page' => 1]))->toHaveKey('image');
    });

    test('hears why a file cannot be opened', function (string $name, string $type, string $contents, string $reason): void {
        askHost(['pdftotext' => Process::result(exitCode: 1)]);

        expect(askToOpen($this->person, ['file' => ($this->file)($name, $type, $contents)]))->is_error->toBeTrue()->content->toContain($reason);
    })->with([
        'another kind' => ['a.zip', 'application/zip', 'PK', 'only images, PDFs and text'],
        'a broken image' => ['a.png', 'image/png', 'no image', 'not a PNG'],
        'a locked PDF' => ['a.pdf', 'application/pdf', '%PDF', 'locked with a password'],
    ]);

    test('names files for a thread, and only files of the conversation', function (): void {
        $id = ($this->file)('a.png', 'image/png', 'x');
        $session = askSessionOf($this->person);
        $prepare = fn (string $callId, array $files) => askClaudeSays($session, ['type' => 'yak.tool_call', 'call_id' => $callId, 'tool' => 'prepare_thread', 'input' => ['title' => 'Fix it', 'description' => 'As in a.png', 'kind' => 'fix', 'files' => $files]]);

        $prepare('c1', [$id + 1]);
        expect(askCommandsTo($session, 'tool_result')[0])->is_error->toBeTrue()->and($this->message->refresh()->thread_draft)->toBeNull();
        $prepare('c2', [$id]);
        expect($this->message->refresh()->thread_draft['files'])->toBe([$id]);
    });
});

test('a thread gets copies of the chosen files and the files of work that was never a question', function (): void {
    Repository::factory()->create(['slug' => 'acme/app']);
    $message = AskMessage::factory()->answered('Yes.')->create(['user_id' => $this->person->id]);
    $file = TaskAttachment::factory()->ofQuestion($message, 'pixels')->create(['original_name' => 'a.png', 'reference' => 'Image #4']);
    $foreign = TaskAttachment::factory()->ofQuestion(AskMessage::factory()->answered()->create(), 'other')->create();
    $thread = ['title' => 'Fix it', 'repo' => 'acme/app', 'mode' => 'fix', 'description' => 'Fix it, see [Image #1]'];

    $this->postJson('/ask/threads', [...$thread, 'send_key' => (string) Str::uuid(), 'message_id' => $message->id, 'files' => [$foreign->id], 'file_refs' => ['Image #1']])->assertJsonValidationErrors('files');
    expect(Thread::query()->count())->toBe(0);

    $this->postJson('/ask/threads', [...$thread, 'send_key' => (string) Str::uuid(), 'message_id' => $message->id, 'files' => [$file->id], 'file_refs' => ['Image #1']])->assertCreated();
    $copy = TaskAttachment::query()->whereNotNull('yak_task_id')->sole();
    expect($copy)->reference->toBe('Image #1')->original_name->toBe('a.png')->context->toBe(TaskAttachment::CONTEXT_REQUEST)
        ->and(Storage::disk('artifacts')->get($copy->disk_path))->toBe('pixels')->and($file->fresh()->ask_message_id)->toBe($message->id);

    $this->post('/ask/threads', [...$thread, 'send_key' => (string) Str::uuid(), 'attachment_refs' => ['Image #1'], 'attachments' => [UploadedFile::fake()->image('b.png')]])->assertCreated();
    expect(TaskAttachment::query()->whereNotNull('yak_task_id')->latest('id')->first())->original_name->toBe('b.png')->reference->toBe('Image #1');
});
