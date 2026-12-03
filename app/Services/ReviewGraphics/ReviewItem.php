<?php

namespace App\Services\ReviewGraphics;

/**
 * One located item of a review: a finding or a question, the file and line it sits on,
 * its kind (`blocks`, `should_fix`, `nit` or `question`) and the id of its inline comment.
 */
final readonly class ReviewItem
{
    public function __construct(
        public string $file,
        public ?int $line,
        public string $kind,
        public ?int $commentId = null,
    ) {}

    /**
     * The kind of a finding of the given severity: `must_fix` blocks, `consider` is a nit.
     */
    public static function kindFor(string $severity): string
    {
        return match ($severity) {
            'must_fix' => 'blocks',
            'should_fix' => 'should_fix',
            default => 'nit',
        };
    }

    /**
     * @return array{file: string, line: int|null, kind: string, comment_id: int|null}
     */
    public function toArray(): array
    {
        return ['file' => $this->file, 'line' => $this->line, 'kind' => $this->kind, 'comment_id' => $this->commentId];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            file: (string) ($data['file'] ?? ''),
            line: isset($data['line']) ? (int) $data['line'] : null,
            kind: (string) ($data['kind'] ?? ''),
            commentId: isset($data['comment_id']) ? (int) $data['comment_id'] : null,
        );
    }
}
