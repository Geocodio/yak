<?php

namespace App\Services\Threads\PullRequests;

use App\Channels\GitHub\AppService;
use App\DataTransferObjects\CIBuildFailure;
use App\Services\TestFailureParser;
use Illuminate\Support\Str;

/**
 * The per-check details stored on a thread repository row: each check's name,
 * state, page on GitHub and, for a failing one, a short excerpt of its output.
 */
class CiCheckDetails
{
    private const EXCERPT_LIMIT = 500;

    /**
     * @param  list<array{name: string, conclusion: ?string, durationSeconds: ?int, url: ?string}>  $runs
     * @return list<array{name: string, state: 'passing'|'failing'|'running', durationSeconds: ?int, excerpt: ?string, url: ?string, testClasses?: list<string>}>
     */
    public static function build(array $runs, ?string $failureOutput): array
    {
        $sections = self::sections($failureOutput);
        $checks = [];

        foreach ($runs as $run) {
            $state = match ($run['conclusion']) {
                null => 'running',
                'success', 'neutral', 'skipped' => 'passing',
                default => 'failing',
            };

            $check = [
                'name' => $run['name'],
                'state' => $state,
                'durationSeconds' => $run['durationSeconds'],
                'excerpt' => $state === 'failing' && isset($sections[$run['name']]) ? self::excerpt($sections[$run['name']]) : null,
                'url' => $run['url'],
            ];
            $checks[$run['name']] = $state === 'failing' ? self::withTestClasses($check, $sections[$run['name']] ?? '') : $check;
        }

        foreach ($sections as $name => $section) {
            if (isset($checks[$name])) {
                continue;
            }

            $checks[$name] = self::withTestClasses(['name' => $name, 'state' => 'failing', 'durationSeconds' => null, 'excerpt' => self::excerpt($section), 'url' => null], $section);
        }

        return array_values($checks);
    }

    /**
     * Fetches the check runs of a commit and builds the details. Empty when
     * GitHub cannot be reached; the failure output alone still names the
     * failing checks.
     *
     * @return list<array{name: string, state: 'passing'|'failing'|'running', durationSeconds: ?int, excerpt: ?string, url: ?string, testClasses?: list<string>}>
     */
    public static function collect(AppService $github, string $repoSlug, string $commitSha, ?string $failureOutput): array
    {
        $installationId = (int) config('yak.channels.github.installation_id');
        $runs = $installationId > 0 && $commitSha !== '' ? $github->getCheckRunSummaries($installationId, $repoSlug, $commitSha) : [];

        return self::build($runs, $failureOutput);
    }

    /**
     * Parses the `## <check name> (<url>)` sections of the failure output.
     *
     * @return array<string, string>
     */
    private static function sections(?string $failureOutput): array
    {
        if ($failureOutput === null || trim($failureOutput) === '') {
            return [];
        }

        $sections = [];

        foreach (preg_split('/\n\n---\n\n/', $failureOutput) ?: [] as $section) {
            // The name can end in brackets of its own, such as "Test (Browser)".
            if (! preg_match('/^## ([^\n]+) \((?:https?:\/\/\S*)?\)[ \t]*(?:\n(.*))?$/s', trim($section), $match)) {
                continue;
            }

            $sections[$match[1]] = trim($match[2] ?? '');
        }

        return $sections;
    }

    private static function excerpt(string $section): string
    {
        return Str::limit($section, self::EXCERPT_LIMIT, '');
    }

    /**
     * Adds the test classes that the output of a check names, an empty list when it names none. Without any output, such
     * as a log that GitHub did not give, nobody knows what failed, and the key stays away.
     *
     * @param  array{name: string, state: 'passing'|'failing'|'running', durationSeconds: ?int, excerpt: ?string, url: ?string}  $check
     * @return array{name: string, state: 'passing'|'failing'|'running', durationSeconds: ?int, excerpt: ?string, url: ?string, testClasses?: list<string>}
     */
    private static function withTestClasses(array $check, string $section): array
    {
        if ($section === '') {
            return $check;
        }

        $tests = array_column(app(TestFailureParser::class)->parse($section), 'test');

        return [...$check, 'testClasses' => array_values(array_unique(array_map(CIBuildFailure::normalizeTestClass(...), $tests)))];
    }
}
