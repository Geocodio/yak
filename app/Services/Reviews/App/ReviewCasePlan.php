<?php

namespace App\Services\Reviews\App;

use App\Http\Requests\Reviews\ReviewPlaceRequest;
use App\Services\PreviewAccess;
use App\Support\SecretRedactor;
use Illuminate\Support\Str;

/**
 * The plan Claude writes for a pull request. Its text comes from a sandbox with untrusted code, so every key is read by
 * name, with a type and a limit, and everything else is dropped.
 *
 * @phpstan-type Check array{output: string, exitCode: int|null}
 * @phpstan-type ReviewCase array{key: string, name: string, kind: 'command'|'email'|'page'|'request'|'test', reason: string, source: array{place: string, quote: string}|null, setup: string, page: string|null, sign_in: list<array<string, mixed>>, steps: list<array<string, mixed>>, expect: list<string>, command: string|null, request: array{method: string, path: string, headers: array<string, string>, body: string|null}|null, runs: int, stand_ins: list<string>, before: Check|null, after: Check|null}
 * @phpstan-type Plan array{save: string, restore: string, notes: list<string>, cases: list<ReviewCase>}
 */
class ReviewCasePlan
{
    public const int CASES = 5;

    private const int COMMAND_CHARACTERS = 20_000;

    private const array KINDS = ['page', 'request', 'command', 'email', 'test'];

    /** The ways a step can touch a page. The tool in the sandbox and the script in the reviewer's page know the same ones. */
    private const array STEP_KINDS = ['open', 'click', 'type', 'select', 'press', 'scroll', 'wait', 'cookie'];

    /**
     * @return Plan
     */
    public static function parse(string $json): array
    {
        $data = json_decode($json, true);
        $data = is_array($data) ? $data : [];
        $cases = [];

        foreach (array_values(array_filter((array) ($data['cases'] ?? []), is_array(...))) as $row) {
            $case = self::reviewCase($row, count($cases) + 1);

            if ($case !== null) {
                $cases[] = $case;
            }

            if (count($cases) === self::CASES) {
                break;
            }
        }

        return [
            'save' => self::command($data['save'] ?? '') ?? '',
            'restore' => self::command($data['restore'] ?? '') ?? '',
            'notes' => array_slice(self::texts($data['notes'] ?? []), 0, 5),
            'cases' => $cases,
        ];
    }

    /**
     * @param  array<array-key, mixed>  $row
     * @return ReviewCase|null
     */
    private static function reviewCase(array $row, int $position): ?array
    {
        $kind = in_array($row['kind'] ?? null, self::KINDS, true) ? $row['kind'] : null;
        $name = self::text($row['name'] ?? '', 60);
        $page = self::path($row['page'] ?? null, allowsNames: true);
        $command = self::command($row['command'] ?? '');
        $setup = self::command($row['setup'] ?? '');
        $request = self::request($row['request'] ?? null);

        $isComplete = match ($kind) {
            'page' => $page !== null,
            'request' => $request !== null,
            'command', 'email', 'test' => $command !== null && $command !== '',
            default => false,
        };

        if ($kind === null || $name === '' || $setup === null || ! $isComplete) {
            return null;
        }

        $source = is_array($row['source'] ?? null) ? $row['source'] : [];
        $place = is_string($source['place'] ?? null) && preg_match(ReviewPlaceRequest::PLACE, $source['place']) === 1 ? Str::limit($source['place'], 500, '') : null;

        return [
            'key' => "case-{$position}",
            'name' => $name,
            'kind' => $kind,
            'reason' => self::text($row['reason'] ?? '', 400),
            'source' => $place === null ? null : ['place' => $place, 'quote' => self::text($source['quote'] ?? '', 200)],
            'setup' => $setup,
            'page' => $page,
            'sign_in' => self::steps($row['sign_in'] ?? []),
            'steps' => self::steps($row['steps'] ?? []),
            'expect' => self::texts($row['expect'] ?? []),
            'command' => $command ?: null,
            'request' => $request,
            'runs' => $kind === 'test' && is_int($row['runs'] ?? null) ? max(1, min(20, $row['runs'])) : 1,
            'stand_ins' => array_slice(self::texts($row['stand_ins'] ?? []), 0, 5),
            'before' => null,
            'after' => null,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function steps(mixed $steps): array
    {
        $clean = [];

        foreach (array_slice(array_values(array_filter((array) $steps, is_array(...))), 0, 20) as $step) {
            if (! in_array($step['do'] ?? null, self::STEP_KINDS, true)) {
                continue;
            }

            $row = ['do' => $step['do']];

            foreach (['selector' => 300, 'text' => 1000, 'name' => 120, 'value' => 1000] as $key => $limit) {
                if (is_string($step[$key] ?? null)) {
                    $row[$key] = Str::limit($step[$key], $limit, '');
                }
            }

            if ($step['do'] === 'open') {
                $row['value'] = self::path($row['value'] ?? null, allowsNames: true) ?? '/';
            }

            $clean[] = $row;
        }

        return $clean;
    }

    /**
     * @return list<string>
     */
    public static function texts(mixed $texts): array
    {
        return array_values(array_filter(array_map(fn (mixed $text): string => self::text($text, 300), array_slice((array) $texts, 0, 10)), fn (string $text): bool => $text !== ''));
    }

    /** A path on the same host. `{{name}}` stands for a value that the setup gives. */
    public static function path(mixed $path, bool $allowsNames = false): ?string
    {
        if (! is_string($path) || strlen($path) > 1000) {
            return null;
        }

        return app(PreviewAccess::class)->isSameHostPath($path) && ($allowsNames || ! str_contains($path, '{{')) ? $path : null;
    }

    /**
     * @return array{method: string, path: string, headers: array<string, string>, body: string|null}|null
     */
    private static function request(mixed $request): ?array
    {
        $path = is_array($request) ? self::path($request['path'] ?? null, allowsNames: true) : null;

        if (! is_array($request) || $path === null) {
            return null;
        }

        $headers = array_filter((array) ($request['headers'] ?? []), fn (mixed $value, int|string $name): bool => is_string($value) && preg_match('/^[A-Za-z0-9-]{1,80}$/', (string) $name) === 1 && preg_match('/[\r\n]/', $value) !== 1, ARRAY_FILTER_USE_BOTH);

        return [
            'method' => in_array($request['method'] ?? null, ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], true) ? $request['method'] : 'GET',
            'path' => $path,
            'headers' => array_slice($headers, 0, 20, true),
            'body' => is_string($request['body'] ?? null) ? Str::limit($request['body'], 20_000, '') : null,
        ];
    }

    /** A command that is too long is dropped and never cut: half a command can do something else. */
    private static function command(mixed $value): ?string
    {
        return is_string($value) && strlen($value) <= self::COMMAND_CHARACTERS ? trim(mb_scrub($value)) : null;
    }

    private static function text(mixed $value, int $limit): string
    {
        return is_string($value) ? trim(Str::limit(SecretRedactor::redact(mb_scrub($value)), $limit)) : '';
    }
}
