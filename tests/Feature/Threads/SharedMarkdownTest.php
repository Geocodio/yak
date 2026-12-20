<?php

use App\Enums\NoteState;
use App\Models\Artifact;
use App\Models\TaskRun;
use App\Models\ThreadNote;
use App\Services\SharedFiles\MarkdownDocument;
use Dom\HTMLDocument;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

require_once __DIR__ . '/Notes/NoteTestHelpers.php';

const PLAN_MARKDOWN = <<<'MD'
# Rollout plan

The plan for acme, in three steps.

## Steps

- **Ship the gateway** behind a flag.
- Move the reports.

<script>alert(1)</script>
[click me](javascript:alert(1))
MD;

function markdownBody(TestResponse $response): string
{
    $base = $response->baseResponse;

    return $base instanceof StreamedResponse ? $response->streamedContent() : (string) file_get_contents($base->getFile()->getPathname());
}

/** The data-yak-id of the first element of this tag in the rendered page whose text starts with the text. */
function renderedIdOf(string $html, string $tag, string $text): string
{
    foreach (HTMLDocument::createFromString($html, LIBXML_NOERROR)->getElementsByTagName($tag) as $element) {
        if (str_starts_with(trim($element->textContent ?? ''), $text)) {
            return (string) $element->getAttribute('data-yak-id');
        }
    }

    throw new LogicException("No {$tag} with {$text}.");
}

it('treats a Markdown file as a page and a text file as text', function () {
    expect((new Artifact(['filename' => 'plan.MD']))->sharedKind())->toBe('report')
        ->and((new Artifact(['filename' => 'notes.txt']))->sharedKind())->toBe('text');
});

it('serves a Markdown file rendered into a sandboxed page with element ids and no script of its own', function () {
    [$thread, $priya] = notesWorldWithRunner();
    Storage::fake('artifacts');
    $file = collectSharedHtml($thread, PLAN_MARKDOWN, 'plan.md');

    $response = $this->actingAs($priya)->get(route('shared-files.raw', ['publicId' => $file->public_id, 'notes' => 1]))->assertOk();
    $body = markdownBody($response);

    expect($response->headers->get('Content-Type'))->toContain('text/html')
        ->and($response->headers->get('Content-Security-Policy'))->toBe('sandbox allow-scripts')
        ->and($response->headers->get('Content-Disposition'))->toStartWith('inline')
        ->and($body)->toContain((string) file_get_contents(public_path('yak-notes.js')))
        ->and($body)->toMatch('/<h1 data-yak-id="[^"]+">Rollout plan<\/h1>/')
        ->and($body)->toContain('<strong data-yak-id=')
        ->and($body)->not->toContain('alert(1)')
        ->and($body)->not->toContain('mermaid');
});

it('serves the Markdown itself as source and as the download', function () {
    [$thread, $priya] = notesWorldWithRunner();
    Storage::fake('artifacts');
    $file = collectSharedHtml($thread, PLAN_MARKDOWN, 'plan.md');

    $source = $this->actingAs($priya)->get(route('shared-files.raw', ['publicId' => $file->public_id, 'source' => 1]))->assertOk();
    $download = $this->actingAs($priya)->get(route('shared-files.raw', ['publicId' => $file->public_id, 'download' => 1]))->assertOk();

    expect(markdownBody($source))->toBe(PLAN_MARKDOWN)
        ->and($source->headers->get('Content-Type'))->toContain('text/plain')
        ->and($source->headers->get('Content-Security-Policy'))->toBe('sandbox')
        ->and(markdownBody($download))->toBe(PLAN_MARKDOWN)
        ->and($download->headers->get('Content-Disposition'))->toStartWith('attachment');
});

it('shows a short page instead of formatting a file over the cap, and still serves its source', function () {
    [$thread, $priya] = notesWorldWithRunner();
    Storage::fake('artifacts');
    $huge = str_repeat("- item\n", intdiv(MarkdownDocument::MAX_FORMATTED_BYTES, 7) + 1);
    $file = collectSharedHtml($thread, $huge, 'huge.md');

    $page = markdownBody($this->actingAs($priya)->get(route('shared-files.raw', ['publicId' => $file->public_id]))->assertOk());
    $source = markdownBody($this->actingAs($priya)->get(route('shared-files.raw', ['publicId' => $file->public_id, 'source' => 1]))->assertOk());

    expect($page)->toContain('too large to show formatted')->and($page)->not->toContain('<li>')
        ->and($source)->toBe($huge);
});

it('loads Mermaid only for a file with a diagram, from a route that needs no session', function () {
    [$thread, $priya] = notesWorldWithRunner();
    Storage::fake('artifacts');
    $file = collectSharedHtml($thread, "# Flow\n\n```mermaid\nsequenceDiagram\n    A->>B: hi\n```\n", 'flow.md');

    $body = markdownBody($this->actingAs($priya)->get(route('shared-files.raw', ['publicId' => $file->public_id]))->assertOk());
    auth()->logout();
    $script = $this->get(route('shared-files.mermaid'))->assertOk();

    expect($body)->toContain('src="' . route('shared-files.mermaid') . '"')
        ->and($body)->toContain('class="language-mermaid"')
        ->and($script->headers->get('Content-Type'))->toContain('javascript');
});

it('pins a note on a Markdown file, moves it to the next version, and tells Claude the element by its text', function () {
    [$thread, $priya] = notesWorldWithRunner();
    Storage::fake('artifacts');
    $file = collectSharedHtml($thread, PLAN_MARKDOWN, 'plan.md');
    $page = markdownBody($this->actingAs($priya)->get(route('shared-files.raw', ['publicId' => $file->public_id]))->assertOk());
    $yakId = renderedIdOf($page, 'li', 'Move the reports');

    postNote($thread->refresh(), $priya, sharedFileNotePayload($file, ['anchor' => ['yakId' => $yakId, 'selector' => '[data-yak-id="' . $yakId . '"]', 'tag' => 'li', 'text' => 'Move the reports.', 'elementPath' => 'body > article:nth-of-type(1) > ul:nth-of-type(1) > li:nth-of-type(2)']]))->assertCreated();
    collectSharedHtml($thread->refresh(), str_replace('in three steps', 'in four steps', PLAN_MARKDOWN), 'plan.md');

    $note = ThreadNote::query()->where('thread_id', $thread->id)->sole();
    expect($note->state)->toBe(NoteState::Ready)->and($note->anchor['version'])->toBe(2);

    sendNotes($thread->refresh(), $priya)->assertOk();

    expect(TaskRun::query()->where('thread_id', $thread->id)->sole()->prompt)
        ->toContain('1. Priya Nair, on shared file plan.md (version 2) at the li element "Move the reports.": Make this card wider.');
});
