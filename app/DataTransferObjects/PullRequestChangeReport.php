<?php

namespace App\DataTransferObjects;

use App\Enums\FileKind;

final readonly class PullRequestChangeReport
{
    /**
     * @param  list<array{kind: FileKind, files: int, additions: int, deletions: int}>  $kinds  Largest first, kinds without files left out.
     */
    public function __construct(
        public int $fileCount,
        public int $additions,
        public int $deletions,
        public array $kinds,
    ) {}

    /**
     * A renamed file counts once, under its new path.
     *
     * @param  list<array<string, mixed>>  $files  Files as GitHub lists them.
     */
    public static function fromFiles(array $files): self
    {
        $perKind = [];
        $additions = 0;
        $deletions = 0;

        foreach ($files as $file) {
            $kind = FileKind::forPath((string) ($file['filename'] ?? ''));
            $fileAdditions = (int) ($file['additions'] ?? 0);
            $fileDeletions = (int) ($file['deletions'] ?? 0);

            $perKind[$kind->name] ??= ['kind' => $kind, 'files' => 0, 'additions' => 0, 'deletions' => 0];
            $perKind[$kind->name]['files']++;
            $perKind[$kind->name]['additions'] += $fileAdditions;
            $perKind[$kind->name]['deletions'] += $fileDeletions;
            $additions += $fileAdditions;
            $deletions += $fileDeletions;
        }

        $kinds = array_values($perKind);
        usort($kinds, fn (array $a, array $b): int => [$b['additions'] + $b['deletions'], $b['files']] <=> [$a['additions'] + $a['deletions'], $a['files']]);

        return new self(count($files), $additions, $deletions, $kinds);
    }
}
