<?php

namespace App\Services\Ask;

use App\Models\TaskAttachment;
use App\Models\User;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;

/**
 * Opens the files of a person's conversation for Claude, which has no file tool there. Images and PDF pages come as
 * pictures, everything readable as text.
 */
class AskAttachments
{
    private const int PART_CHARACTERS = 30_000;

    private const int PDF_SECONDS = 30;

    /** In pixels, for the longest side of a PDF page. */
    private const int PAGE_SIZE = 1568;

    public function __construct(private readonly AskPictures $pictures) {}

    /**
     * @return array{0: string, 1: ?string} what Claude reads, and an image to look at
     *
     * @throws PictureRefused
     */
    public function open(User $person, int $id, int $part = 1, ?int $page = null): array
    {
        $attachment = TaskAttachment::query()->whereIn('ask_message_id', $person->askMessages()->select('id'))->find($id)
            ?? throw new PictureRefused('There is no file with this number in the conversation. It can be gone, because Yak deletes a file with its question.');

        if (! Storage::disk('artifacts')->exists($attachment->disk_path)) {
            throw new PictureRefused("The file {$attachment->original_name} is gone.");
        }

        return match ($attachment->previewKind()) {
            'image' => ["This is {$attachment->original_name}.", $this->pictures->forClaude($this->contents($attachment))],
            'pdf' => $page === null ? [$this->part($attachment, $this->textOfPdf($attachment), $part), null] : ["This is page {$page} of {$attachment->original_name}.", $this->pictures->forClaude($this->pageOfPdf($attachment, $page))],
            'text' => [$this->part($attachment, mb_scrub($this->contents($attachment)), $part), null],
            default => throw new PictureRefused("This conversation cannot open {$attachment->original_name}, only images, PDFs and text files. Tell the person. A thread can work with the file."),
        };
    }

    private function contents(TaskAttachment $attachment): string
    {
        return (string) Storage::disk('artifacts')->get($attachment->disk_path);
    }

    private function part(TaskAttachment $attachment, string $text, int $part): string
    {
        $parts = max(1, (int) ceil(mb_strlen($text) / self::PART_CHARACTERS));

        if ($part < 1 || $part > $parts) {
            throw new PictureRefused("{$attachment->original_name} has {$parts} part(s).");
        }

        return "{$attachment->original_name}, part {$part} of {$parts}:\n\n" . mb_substr($text, ($part - 1) * self::PART_CHARACTERS, self::PART_CHARACTERS);
    }

    private function textOfPdf(TaskAttachment $attachment): string
    {
        // Each page ends with a form feed, also one without text.
        $pages = explode("\f", (string) preg_replace('/\f$/D', '', mb_scrub($this->poppler($attachment, ['pdftotext', '-layout', $attachment->absolutePath(), '-']))));

        return implode("\n\n", array_map(
            fn (string $text, int $index): string => '[Page ' . ($index + 1) . "]\n" . (trim($text) === '' ? 'No text on this page. Open it with `page` to see it.' : rtrim($text)),
            $pages,
            array_keys($pages),
        ));
    }

    private function pageOfPdf(TaskAttachment $attachment, int $page): string
    {
        return $this->poppler($attachment, ['pdftoppm', '-png', '-scale-to', (string) self::PAGE_SIZE, '-f', (string) $page, '-l', (string) $page, $attachment->absolutePath()]);
    }

    /**
     * @param  list<string>  $command
     */
    private function poppler(TaskAttachment $attachment, array $command): string
    {
        $result = Process::timeout(self::PDF_SECONDS)->run($command);

        if ($result->failed() || $result->output() === '') {
            throw new PictureRefused("{$attachment->original_name} could not be read. It can be broken or locked with a password, or it does not have this page.");
        }

        return $result->output();
    }
}
