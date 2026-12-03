<?php

namespace App\Services\ReviewGraphics;

/**
 * The body of a plain review in four parts, so it can be composed again with graphics:
 * what comes before the verdict, the verdict block, the findings table and everything after.
 * An empty part is left out, and the parts are joined with a blank line.
 */
final readonly class ReviewBodyParts
{
    public function __construct(
        public string $before,
        public string $verdict,
        public string $table,
        public string $after,
    ) {}

    public function text(): string
    {
        return $this->with($this->verdict, $this->table);
    }

    /**
     * The body with another verdict block and table, and an optional block after the table.
     */
    public function with(string $verdict, string $table, string $afterTable = ''): string
    {
        return implode("\n\n", array_filter(
            [$this->before, $verdict, $table, $afterTable, $this->after],
            fn (string $part): bool => $part !== '',
        ));
    }

    /**
     * @return array{before: string, verdict: string, table: string, after: string}
     */
    public function toArray(): array
    {
        return ['before' => $this->before, 'verdict' => $this->verdict, 'table' => $this->table, 'after' => $this->after];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            before: (string) ($data['before'] ?? ''),
            verdict: (string) ($data['verdict'] ?? ''),
            table: (string) ($data['table'] ?? ''),
            after: (string) ($data['after'] ?? ''),
        );
    }
}
