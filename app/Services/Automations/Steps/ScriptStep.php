<?php

namespace App\Services\Automations\Steps;

use App\Models\Repository;
use App\Services\IncusSandboxManager;
use App\Support\SecretRedactor;
use Closure;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Str;

/**
 * A shell script that the card holds, run before the agent in a fresh copy of the repository's sandbox, never on the
 * Yak host. Exit 0 goes on, with what it printed as data for the agent; exit 78 means there is nothing to do, and its
 * last line says why; any other exit fails the run. It runs as the sandbox user, in the checkout, with no GitHub token.
 */
class ScriptStep implements CodeStep
{
    /** The exit code that says there is nothing to do: EX_CONFIG of sysexits.h, which no common tool exits with by accident. */
    public const int NOTHING_TO_DO = 78;

    public const int TIME_LIMIT_SECONDS = 120;

    public const int OUTPUT_LIMIT_BYTES = 16384;

    /** The least that is read before the part that is kept, so a token that only a pattern recognizes is still whole there. */
    private const int MARGIN_BYTES = 4096;

    /** The exit code of `timeout` when it stopped the script. */
    private const int TIMED_OUT = 124;

    /** Seconds between TERM and KILL for a script over its limit. */
    private const int KILL_AFTER_SECONDS = 5;

    /** What the command writes on stderr when `timeout` stopped the script. */
    public const string TIMED_OUT_MARKER = 'yak-step-timed-out';

    /** How the script ended the last time {@see items()} ran it; the run keeps it for its detail. */
    public ?ScriptResult $result = null;

    public function __construct(private readonly IncusSandboxManager $sandboxes) {}

    public function name(): string
    {
        return 'script';
    }

    public function label(): string
    {
        return 'A script';
    }

    public function defaults(): array
    {
        return ['script' => ''];
    }

    public function items(Repository $repository, array $settings, bool $isDryRun, Closure $say): array
    {
        $this->result = null;
        $script = (string) ($settings['script'] ?? '');

        if (trim($script) === '') {
            throw new StepFailed('The script is empty.');
        }

        if ($isDryRun) {
            $say('A dry run does not run the script.');

            return [];
        }

        // Making a sandbox takes many seconds, which a web request never waits on: the runner queues the steps.
        if (! app()->runningInConsole()) {
            throw new StepFailed('A script runs only in a queued job.');
        }

        $result = $this->result = $this->run($repository, $script);

        if ($result->hasTimedOut) {
            throw new StepFailed('The script ran longer than ' . self::TIME_LIMIT_SECONDS . ' seconds.');
        }

        if ($result->exitCode === self::NOTHING_TO_DO) {
            $say($result->lastLine() !== '' ? $result->lastLine() : 'The script found nothing to do.');

            return [];
        }

        if ($result->exitCode !== 0) {
            throw new StepFailed("The script exited with code {$result->exitCode}" . ($result->lastLine() !== '' ? ": {$result->lastLine()}" : '.'));
        }

        return [new WorkItem('script', 'What the script printed', null, ['output' => $result->output])];
    }

    /**
     * The shell command that runs the script file in the directory. `timeout` stops it at the limit with TERM, and with
     * KILL a few seconds later when it ignores TERM. Only then does the command write {@see TIMED_OUT_MARKER} on stderr,
     * so a script that exits 124 or 137 by itself keeps its own exit. Stdout is the last
     * `$keepBytes` bytes the script printed.
     */
    public static function command(string $directory, string $file, int $keepBytes, int $limit = self::TIME_LIMIT_SECONDS, int $killAfter = self::KILL_AFTER_SECONDS): string
    {
        $script = escapeshellarg("{$file}.sh");
        $output = escapeshellarg("{$file}.out");

        return 'cd ' . escapeshellarg($directory) . " && timeout -k {$killAfter} {$limit} bash {$script} < /dev/null > {$output} 2>&1; code=\$?; "
            . "{ [ \$code -eq 124 ] || [ \$code -eq 137 ]; } && [ \$SECONDS -ge {$limit} ] && echo " . self::TIMED_OUT_MARKER . ' >&2; '
            . "tail -c {$keepBytes} {$output}; exit \$code";
    }

    private function run(Repository $repository, string $script): ScriptResult
    {
        // The sandbox holds the forwarded variables, so their values and the repository's build credentials never reach the board.
        $secrets = array_map('strval', [...array_map(fn (string $name): string => (string) getenv($name), IncusSandboxManager::passthroughNames()), ...array_values($repository->build_credentials ?? [])]);
        // Three times the longest value, because a replacement can make the text in front of the kept part up to that much longer.
        $margin = max(self::MARGIN_BYTES, 3 * max([0, ...array_map(strlen(...), $secrets)]));
        $readBytes = self::OUTPUT_LIMIT_BYTES + $margin + 1;
        $container = 'script-' . now()->getTimestamp() . '-' . Str::lower(Str::random(8));

        try {
            $this->sandboxes->createContainer($container, $repository, $repository->isPublicOnGitHub(), ['repository' => $repository->slug]);
            $this->sandboxes->run($container, 'cat > /tmp/yak-step.sh', timeout: 30, input: $script);

            // A sandbox that took too long to make is a broken step, not a script over its limit, so only this call is caught.
            try {
                $process = $this->sandboxes->run($container, self::command(IncusSandboxManager::workspacePath(), '/tmp/yak-step', $readBytes), timeout: self::TIME_LIMIT_SECONDS + self::KILL_AFTER_SECONDS + 25);
            } catch (ProcessTimedOutException) {
                return new ScriptResult(self::TIMED_OUT, '', hasTimedOut: true);
            }
        } finally {
            $this->sandboxes->destroy($container);
        }

        $printed = $process->output();
        $output = SecretRedactor::redactExact($printed, $secrets);
        $isCut = strlen($printed) >= $readBytes;

        // What was read can start in the middle of a value, which no longer matches, so its start is never kept.
        if ($isCut) {
            $output = substr($output, $margin);
        }

        // The end is kept: its last line says why a run stops or fails.
        if ($isCut || strlen($output) > self::OUTPUT_LIMIT_BYTES) {
            $output = "[The output was cut to its last 16 KB.]\n" . substr($output, -self::OUTPUT_LIMIT_BYTES);
        }

        // A script may print any bytes; invalid UTF-8 would empty the JSON of the payload and of the board.
        return new ScriptResult($process->exitCode() ?? 1, mb_scrub($output, 'UTF-8'), hasTimedOut: str_contains($process->errorOutput(), self::TIMED_OUT_MARKER));
    }
}
