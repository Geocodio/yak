<?php

namespace App\Services\Automations\Steps;

use App\Models\Repository;
use App\Services\IncusSandboxManager;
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

    /** The exit code of `timeout` when it stopped the script. */
    private const int TIMED_OUT = 124;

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

    private function run(Repository $repository, string $script): ScriptResult
    {
        $container = 'script-' . now()->getTimestamp() . '-' . Str::lower(Str::random(8));
        $directory = IncusSandboxManager::workspacePath();

        try {
            $this->sandboxes->createContainer($container, $repository, $repository->isPublicOnGitHub(), ['repository' => $repository->slug]);
            $this->sandboxes->run($container, 'cat > /tmp/yak-step.sh', timeout: 30, input: $script);

            $limit = self::TIME_LIMIT_SECONDS;
            // A script that ignores TERM gets KILL 5 seconds later and exits 137; past the limit that is still the time limit.
            $process = $this->sandboxes->run(
                $container,
                'cd ' . escapeshellarg($directory) . " && timeout -k 5 {$limit} bash /tmp/yak-step.sh < /dev/null > /tmp/yak-step.out 2>&1; code=\$?; [ \$code -eq 137 ] && [ \$SECONDS -ge {$limit} ] && code=" . self::TIMED_OUT . '; tail -c ' . (self::OUTPUT_LIMIT_BYTES + 1) . ' /tmp/yak-step.out; exit $code',
                timeout: $limit + 30,
            );
        } catch (ProcessTimedOutException) {
            return new ScriptResult(self::TIMED_OUT, '', hasTimedOut: true);
        } finally {
            $this->sandboxes->destroy($container);
        }

        // A script may print any bytes; invalid UTF-8 would empty the JSON of the payload and of the board.
        $output = $process->output();

        // The end is kept: its last line says why a run stops or fails.
        if (strlen($output) > self::OUTPUT_LIMIT_BYTES) {
            $output = "[The output was cut to its last 16 KB.]\n" . substr($output, -self::OUTPUT_LIMIT_BYTES);
        }

        return new ScriptResult($process->exitCode() ?? 1, mb_scrub($output, 'UTF-8'), hasTimedOut: $process->exitCode() === self::TIMED_OUT);
    }
}
