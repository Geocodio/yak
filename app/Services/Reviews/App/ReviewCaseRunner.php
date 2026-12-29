<?php

namespace App\Services\Reviews\App;

use App\Services\IncusSandboxManager;
use App\Support\SecretRedactor;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Runs a case inside a sandbox with the `yak-case` tool. Everything it returns was made by code of the branch, so each
 * value is checked and cut here before it is saved.
 *
 * @phpstan-type Command array{command: string, output: string, ok: bool}
 * @phpstan-type Session array{cookies: list<array{name: string, value: string, path: string, httpOnly: bool}>, storage: array<string, string>}
 * @phpstan-type Result array{ok: bool, error: string|null, page: string|null, steps: list<array<string, mixed>>, expect: list<string>, ran: list<Command>, session: Session, output: string|null, exitCode: int|null}
 */
class ReviewCaseRunner
{
    public const string TOOL = '/usr/local/bin/yak-case';

    /** For the plan and the saved data. Outside /tmp, which is empty again after a sandbox slept. */
    public const string DIRECTORY = '/var/lib/yak-cases';

    private const string MARKER = '@@yak-case-result@@';

    private const int OUTPUT_CHARACTERS = 6000;

    public function __construct(private readonly IncusSandboxManager $sandbox) {}

    public function install(string $container): void
    {
        $this->sandbox->pushFile($container, base_path('sandbox-tools/yak-case/yak-case.mjs'), self::TOOL);
        $this->sandbox->run($container, 'chmod 755 ' . self::TOOL . ' && install -d -o yak -g yak ' . self::DIRECTORY, timeout: 10, asRoot: true)->throw();
    }

    /** Lets Claude check its own plan with `yak-case try` against the app that runs in the sandbox. */
    public function configure(string $container, string $baseUrl): void
    {
        $this->sandbox->run($container, self::TOOL . ' config', timeout: 15, input: json_encode($this->settings($baseUrl), JSON_THROW_ON_ERROR))->throw();
    }

    /**
     * @return array{url: string, workspace: string, script: string, timeoutSeconds: int}
     */
    private function settings(string $baseUrl): array
    {
        return [
            'url' => $baseUrl,
            'workspace' => IncusSandboxManager::workspacePath(),
            // The reviewer's page takes the same steps with the same code.
            'script' => Str::between((string) file_get_contents(public_path('yak-notes.js')), '// case-steps:start', '// case-steps:end'),
            'timeoutSeconds' => (int) config('yak.review_app.case_timeout_seconds') - 10,
        ];
    }

    /**
     * @param  'prepare'|'prove'|'save'  $action
     * @param  array<string, mixed>  $plan  the save and restore commands
     * @param  array<string, mixed>|null  $case
     * @return Result
     */
    public function run(string $container, string $action, string $baseUrl, array $plan, ?array $case, bool $isBase = false): array
    {
        $timeout = (int) config('yak.review_app.case_timeout_seconds');
        $input = json_encode([
            ...$this->settings($baseUrl),
            'action' => $action,
            'save' => $plan['save'] ?? '',
            'restore' => $plan['restore'] ?? '',
            'case' => $case,
            'isBase' => $isBase,
        ], JSON_THROW_ON_ERROR);

        $result = $this->sandbox->run($container, self::TOOL . ' run', timeout: $timeout, input: $input);
        $json = Str::afterLast($result->output(), self::MARKER);
        $answer = $json === $result->output() ? null : json_decode(trim($json), true);

        if (! is_array($answer)) {
            throw new RuntimeException('The case did not finish: ' . (self::text(trim($result->errorOutput()), 500) ?: 'the tool gave no answer'));
        }

        return self::clean($answer);
    }

    /**
     * @param  array<array-key, mixed>  $answer
     * @return Result
     */
    public static function clean(array $answer): array
    {
        $ran = array_values(array_filter((array) ($answer['ran'] ?? []), is_array(...)));

        return [
            'ok' => ($answer['ok'] ?? false) === true,
            'error' => self::text($answer['error'] ?? null, 1000),
            'page' => ReviewCasePlan::path($answer['page'] ?? null),
            'steps' => ReviewCasePlan::steps($answer['steps'] ?? []),
            'expect' => ReviewCasePlan::texts($answer['expect'] ?? []),
            'ran' => array_map(fn (array $command): array => [
                'command' => self::text($command['command'] ?? '', 4000) ?? '',
                'output' => self::text($command['output'] ?? '', self::OUTPUT_CHARACTERS) ?? '',
                'ok' => ($command['ok'] ?? false) === true,
            ], array_slice($ran, 0, 20)),
            'session' => self::session((array) ($answer['session'] ?? [])),
            'output' => self::text($answer['output'] ?? null, self::OUTPUT_CHARACTERS * 4),
            'exitCode' => is_int($answer['exitCode'] ?? null) ? $answer['exitCode'] : null,
        ];
    }

    /**
     * Only names and values that fit in a cookie header, and never one of Yak's own: `__Host-yak_preview` opens the copy.
     *
     * @param  array<array-key, mixed>  $session
     * @return Session
     */
    private static function session(array $session): array
    {
        $cookies = [];

        foreach (array_slice(array_values((array) ($session['cookies'] ?? [])), 0, 30) as $cookie) {
            $name = is_array($cookie) ? ($cookie['name'] ?? null) : null;
            $value = is_array($cookie) ? ($cookie['value'] ?? null) : null;

            if (is_string($name) && is_string($value) && preg_match('/^[A-Za-z0-9!#$%&\'*+.^_`|~-]{1,120}$/', $name) === 1 && stripos($name, '__Host-yak') !== 0 && preg_match('/^[\x21\x23-\x2B\x2D-\x3A\x3C-\x5B\x5D-\x7E]{0,4000}$/', $value) === 1) {
                $path = ReviewCasePlan::path($cookie['path'] ?? '/') ?? '/';
                $cookies[] = ['name' => $name, 'value' => $value, 'path' => str_contains($path, ';') ? '/' : $path, 'httpOnly' => ($cookie['httpOnly'] ?? false) === true];
            }
        }

        $storage = [];

        foreach (array_slice((array) ($session['storage'] ?? []), 0, 30, true) as $key => $value) {
            if (is_string($value) && strlen($value) <= 20_000) {
                $storage[(string) $key] = $value;
            }
        }

        return ['cookies' => $cookies, 'storage' => $storage];
    }

    private static function text(mixed $value, int $limit): ?string
    {
        return is_string($value) ? Str::limit(SecretRedactor::redact(mb_scrub($value)), $limit) : null;
    }
}
