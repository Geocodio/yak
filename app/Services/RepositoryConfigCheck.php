<?php

namespace App\Services;

use App\Channels\GitHub\AppService;
use App\Models\Repository;
use App\Services\CoOwner\CoOwnerGateStatus;
use App\Support\Docs;
use App\Support\MarkdownText;
use App\Support\YamlKeyLocator;
use Illuminate\Support\Str;

/**
 * Posts the `yak / config` check run on a pull request that changes `.yak/`.
 * It reads the files at the pull request's head commit only.
 */
class RepositoryConfigCheck
{
    public const CHECK_NAME = 'yak / config';

    private const MAX_ANNOTATIONS = 50;

    private const MAX_LISTED_PER_FILE = 30;

    public function __construct(
        private AppService $github,
        private RepositoryConfigParser $parser,
    ) {}

    /**
     * @return array<string, mixed>|null the posted payload, or null when the pull request touches no `.yak/` file
     */
    public function run(Repository $repository, int $pullRequestNumber, string $headSha): ?array
    {
        $installationId = (int) config('yak.channels.github.installation_id');
        $slug = $repository->github_full_name;

        $filenames = collect($this->github->listPullRequestFilesOrFail($installationId, $slug, $pullRequestNumber))
            ->map(fn (array $file): string => (string) ($file['filename'] ?? ''));
        $changesYak = $filenames->contains(fn (string $filename): bool => str_starts_with($filename, '.yak/'));

        if (! $changesYak) {
            return null;
        }

        $failures = [];
        $annotations = [];
        $errorCounts = [];
        $dataByFile = [];
        $contentByFile = [];

        $fail = function (string $file, string $text, string $annotation, int $line) use (&$failures, &$annotations): void {
            $failures[$file][] = $text;
            $annotations[] = [
                'path' => ".yak/{$file}",
                'start_line' => $line,
                'end_line' => $line,
                'annotation_level' => 'failure',
                'message' => $annotation,
            ];
        };

        foreach (RepositoryConfigParser::FILES as $file) {
            $content = $this->github->getFileContents($installationId, $slug, ".yak/{$file}", $headSha);

            if ($content === null) {
                continue;
            }

            $contentByFile[$file] = $content;
            $result = $this->parser->parse($file, $content);

            if ($result['errors'] === []) {
                $dataByFile[$file] = $result['data'];

                continue;
            }

            foreach ($result['errors'] as $index => $error) {
                $key = Str::before($error, ': ');
                $line = count($annotations) < self::MAX_ANNOTATIONS ? YamlKeyLocator::line($content, $key) : 1;
                $fail($file, MarkdownText::code($key) . ': ' . MarkdownText::inline(Str::after($error, ': ')), $error, $line);
                $errorCounts[$file] = ($errorCounts[$file] ?? 0) + 1;
            }
        }

        $notes = $this->coOwnerWarnings($repository, $dataByFile['config.yml']['co_owner_gate']['mode'] ?? null);

        $isValid = $failures === [];
        $hasNoFiles = $isValid && $contentByFile === [];

        $payload = [
            'name' => self::CHECK_NAME,
            'head_sha' => $headSha,
            'status' => 'completed',
            'conclusion' => $isValid ? 'success' : 'failure',
            'output' => [
                'title' => $hasNoFiles ? 'No .yak/ files in this commit' : ($isValid ? '.yak/ is valid' : $this->title($errorCounts)),
                'summary' => match (true) {
                    $hasNoFiles => "This pull request's head commit has no `.yak/` files, so Yak has nothing to read from it. " . $this->link()
                        . implode('', array_map(fn (string $note): string => "\n\n{$note}", $notes)),
                    $isValid => $this->passingSummary($dataByFile, $contentByFile, $notes, $repository->default_branch),
                    default => $this->failingSummary($failures, array_keys($dataByFile), $notes),
                },
                'annotations' => array_slice($annotations, 0, self::MAX_ANNOTATIONS),
            ],
        ];

        $this->github->createCheckRun($installationId, $slug, $payload);

        return $payload;
    }

    /**
     * Warnings about the co-owner gate. They never fail the check.
     *
     * @return list<string>
     */
    private function coOwnerWarnings(Repository $repository, ?string $headMode): array
    {
        $mode = $headMode ?? $repository->settings()->coOwnerGateMode();

        if ($mode !== 'enforce') {
            return [];
        }

        try {
            $resolves = app(CoOwnerGateStatus::class)->fallbackOwner($repository)['resolves'] ?? false;
        } catch (\Throwable $exception) {
            report($exception);

            return [];
        }

        return $resolves ? [] : ['co_owner_gate.mode is enforce, but no fallback owner resolves, so held changes go to people who administer the repository.'];
    }

    /** @param array<string, int> $errorCounts */
    private function title(array $errorCounts): string
    {
        $parts = [];

        foreach ($errorCounts as $file => $count) {
            if ($count > 0) {
                $parts[] = $count . ' ' . Str::plural('error', $count) . " in .yak/{$file}";
            }
        }

        return implode(', ', $parts);
    }

    /**
     * @param  array<string, list<string>>  $failures
     * @param  list<string>  $passed
     * @param  list<string>  $notes
     */
    private function failingSummary(array $failures, array $passed, array $notes): string
    {
        $summary = "Yak checked the `.yak/` files on this pull request's head commit. Merging it as is would leave Yak on the last valid version of the files that fail.\n";

        foreach ($failures as $file => $items) {
            $summary .= "\n### .yak/{$file}\n\n";
            foreach (array_slice($items, 0, self::MAX_LISTED_PER_FILE) as $item) {
                $summary .= "- {$item}\n";
            }
            if (count($items) > self::MAX_LISTED_PER_FILE) {
                $summary .= '- and ' . (count($items) - self::MAX_LISTED_PER_FILE) . " more\n";
            }
        }

        if ($passed !== []) {
            $summary .= "\n### Passed\n\n";
            foreach ($passed as $file) {
                $summary .= "- `.yak/{$file}`\n";
            }
        }

        foreach ($notes as $note) {
            $summary .= "\n{$note}\n";
        }

        return $summary . "\nMake this check required in branch protection to block merges that would break Yak's config. " . $this->link();
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, string>  $contents
     * @param  list<string>  $notes
     */
    private function passingSummary(array $data, array $contents, array $notes, string $defaultBranch): string
    {
        $rows = [];

        foreach ($data as $file => $value) {
            $rows[] = "| `{$file}` | " . match ($file) {
                'config.yml' => 'Valid. Co-owner gate: ' . $this->modeText($value['co_owner_gate']['mode'] ?? null) . '.',
                'preview.yml' => "Valid. Port {$value['port']}, health probe " . MarkdownText::code((string) $value['health_probe_path']) . '.',
                'risk-profile.yml' => $this->concernsSummary($value),
                'AGENTS.md' => 'Valid. ' . number_format(mb_strlen($contents[$file])) . ' characters.',
                default => 'Valid.',
            } . ' |';
        }

        return "| File | Result |\n| --- | --- |\n" . implode("\n", $rows) . "\n"
            . implode('', array_map(fn (string $note): string => "\n{$note}\n", $notes))
            . "\nThese settings apply once this pull request merges into " . MarkdownText::code($defaultBranch) . '. ' . $this->link();
    }

    /**
     * @param  array<string, mixed>  $value
     */
    private function concernsSummary(array $value): string
    {
        $concerns = (array) ($value['concerns'] ?? []);
        $alwaysHuman = count(array_filter($concerns, fn (mixed $concern): bool => ($concern['approval'] ?? 'always_human') === 'always_human'));

        return 'Valid. ' . count($concerns) . ' ' . Str::plural('concern', count($concerns))
            . " ({$alwaysHuman} always human, " . (count($concerns) - $alwaysHuman) . ' when tested).';
    }

    private function modeText(?string $mode): string
    {
        return $mode === null ? '**not set**, so it is **' . config('yak.co_owner_gate.default_mode') . '**' : "**{$mode}**";
    }

    private function link(): string
    {
        return '[How .yak/ works](' . Docs::url('repositories.config') . ')';
    }
}
