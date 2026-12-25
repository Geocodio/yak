<?php

namespace App\Support;

use App\Models\YakTask;

/**
 * Names the specific thing that started an automated task -- the Sentry
 * issue or the flaky tests -- so the thread page and the PR body can say
 * exactly what the work is about, not just which channel it came from.
 */
class TaskTrigger
{
    /**
     * @return array{label: string, url: ?string, lines: list<array{text: string, url: ?string}>}|null
     */
    public static function describe(YakTask $task): ?array
    {
        /** @var array<string, mixed> $context */
        $context = json_decode((string) $task->context, true) ?: [];

        return match ((string) $task->source) {
            'sentry' => [
                'label' => 'Sentry issue ' . ($context['sentry_issue_id'] ?? $task->external_id),
                'url' => TaskSourceUrl::resolve($task),
                'lines' => ($context['error'] ?? '') !== '' ? [['text' => (string) $context['error'], 'url' => null]] : [],
            ],
            'flaky-test' => [
                'label' => 'CI build',
                'url' => TaskSourceUrl::resolve($task),
                'lines' => array_map(
                    fn (array $test): array => [
                        'text' => (string) $test['test_name'],
                        'url' => $test['build_urls'][0] ?? null,
                    ],
                    array_values($context['tests'] ?? []),
                ),
            ],
            'ci-failure' => [
                'label' => 'CI job ' . ($context['job_name'] ?? $task->external_id),
                'url' => TaskSourceUrl::resolve($task),
                'lines' => array_map(
                    fn (array $failure): array => [
                        'text' => (string) $failure['branch'],
                        'url' => $failure['job_url'] ?? null,
                    ],
                    array_values(array_filter($context['failures'] ?? [], is_array(...))),
                ),
            ],
            'preview-repair' => [
                'label' => 'Failed preview of ' . ($context['branch_name'] ?? 'a branch'),
                'url' => $task->external_url,
                'lines' => self::previewErrorLines((string) ($context['error_excerpt'] ?? '')),
            ],
            default => null,
        };
    }

    /**
     * The last line of the output. A dot line such as `acme/package ........ DONE` is a step that did not fail, so it
     * is never named as the error.
     *
     * @return list<array{text: string, url: null}>
     */
    private static function previewErrorLines(string $excerpt): array
    {
        $line = (string) collect(explode("\n", TerminalText::plain($excerpt)))->map(fn (string $line): string => trim($line))->filter()->last();

        if ($line === '' || preg_match('/ \.{4,}(?!.*\bFAIL)/', $line) === 1) {
            return [];
        }

        return [['text' => $line, 'url' => null]];
    }
}
