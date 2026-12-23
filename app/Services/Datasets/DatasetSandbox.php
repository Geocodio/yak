<?php

namespace App\Services\Datasets;

use App\DataTransferObjects\DatasetUnitState;
use App\Exceptions\DatasetCommandFailed;
use App\Models\Dataset;
use App\Models\Repository;
use App\Services\IncusSandboxManager;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Sleep;
use Throwable;

/**
 * The temporary container that downloads a dataset. It is copied from the repository's own
 * sandbox template, holds the dataset's master volume, and runs the download command as a
 * detached systemd unit so the job that started it can end and ask again later. The login
 * values reach the container through stdin only.
 *
 * `create()` deletes a container with the same name, so callers hold one lock per dataset
 * around every use of one sandbox.
 */
class DatasetSandbox
{
    public const VOLUME_PATH = '/data/volume';

    private const UNIT = 'yak-data';

    private const FOLDER = '/run/yak-data';

    private const LOG = '/var/log/yak-data.log';

    private const MAX_NAME_LENGTH = 63;

    private const QUERY_TIMEOUT = 60;

    private const TIMED_OUT = 124;

    /**
     * Removes what injectGitCredentials writes for the `yak` user (the git helper and the gh token file), then
     * proves both are gone: `git config --get-all` must answer 1 (no such key); any other status is an error.
     */
    private const CLEAR_CREDENTIALS = <<<'SH'
        git config --global --unset-all credential.https://github.com.helper
        rm -f /home/yak/.config/yak/gh-token
        git config --global --get-all credential.https://github.com.helper >/dev/null 2>&1
        [ "$?" -eq 1 ] && [ ! -e /home/yak/.config/yak/gh-token ]
        SH;

    private const COPY_TIMEOUT = 600;

    private const STOP_SECONDS = 60;

    private const FINGERPRINT_TIMEOUT = 700;

    private const TAIL_BYTES = 65536;

    private const TAIL_CHARACTERS = 4000;

    /** Checks out the newest commit of the default branch, also when /workspace holds no checkout or local changes. */
    private const CHECKOUT = <<<'SH'
        set -e
        cd "$3"
        [ -d .git ] || git init -q
        git remote set-url origin "$1" 2>/dev/null || git remote add origin "$1"
        git fetch -q origin "refs/heads/$2"
        git checkout -q -f --detach FETCH_HEAD
        git clean -fdq
        git rev-parse HEAD
        SH;

    public function __construct(
        private readonly DatasetVolumes $volumes,
        private readonly IncusSandboxManager $sandboxes,
    ) {}

    /**
     * The container name: the volume name, shortened with a hash when it is longer than Incus allows.
     */
    public function name(Dataset $dataset): string
    {
        $name = $dataset->volume_name;

        return strlen($name) <= self::MAX_NAME_LENGTH
            ? $name
            : rtrim(substr($name, 0, self::MAX_NAME_LENGTH - 9), '-') . '-' . substr(sha1($name), 0, 8);
    }

    /**
     * Copies the template, attaches the master volume and, for a repository's own command, checks out the
     * head of the default branch. The S3 form shares one login between all repositories, so it never runs in
     * a container that a repository controls: it copies the trusted base template and checks out nothing.
     *
     * @return string|null the commit that is checked out, null for the S3 form
     */
    public function create(Dataset $dataset, Repository $repository, DatasetConfig $config): ?string
    {
        $sandbox = $this->name($dataset);
        $isPublic = ($repository->fresh() ?? $repository)->isPublicOnGitHub();
        $source = $config->isCommand()
            ? $this->sandboxes->resolveSource($repository)
            : $this->sandboxes->resolveBaseSource();

        $this->remove($sandbox);

        try {
            $this->must('copy', ['incus', 'copy', $source, $sandbox], timeout: self::COPY_TIMEOUT);
            $this->limit($sandbox);

            if ($isPublic) {
                $this->sandboxes->removePrivateAccess($sandbox);
            }

            $this->volumes->createVolume($dataset->volume_name, $dataset->size_cap_gb);
            $this->volumes->attach($sandbox, $dataset->volume_name, self::VOLUME_PATH);
            $this->must('start', ['incus', 'start', $sandbox], timeout: 120);
            $this->waitUntilReady($sandbox);
            $this->volumes->giveToSandboxUser($sandbox, self::VOLUME_PATH);

            return $config->isCommand() ? $this->checkOut($sandbox, $repository, $isPublic) : null;
        } catch (Throwable $failure) {
            try {
                $this->remove($sandbox);
            } catch (Throwable $cleanupFailure) {
                Log::channel('yak')->warning('Could not delete the data sandbox after a failed create', ['sandbox' => $sandbox, 'error' => $this->volumes->scrub($cleanupFailure->getMessage())]);
            }

            throw $failure instanceof ProcessTimedOutException ? DatasetCommandFailed::for('create', self::TIMED_OUT, 'The command timed out.') : $failure;
        }
    }

    /**
     * Starts the download as a detached unit. Returns at once; `state()` tells how it goes.
     *
     * @param  list<string>  $versions  versions the volume already holds
     */
    public function start(Dataset $dataset, DatasetConfig $config, array $versions): void
    {
        $sandbox = $this->name($dataset);
        $secrets = DatasetSecrets::for($config);
        $plain = ['YAK_DATA_DIR' => self::VOLUME_PATH, 'YAK_DATA_VERSIONS' => implode(' ', $versions)];
        $script = $config->command;

        if (! $config->isCommand()) {
            $source = DatasetSource::fromConfig();
            $plain += [
                'YAK_DATA_S3_BUCKET' => $source->bucket(),
                'YAK_DATA_S3_ENDPOINT' => $source->endpoint(),
                'YAK_DATA_S3_REGION' => $source->region(),
                'YAK_DATA_S3_PATH_STYLE' => $source->usesPathStyle() ? '1' : '0',
                'YAK_DATA_S3_PREFIX' => (string) $config->prefix,
                'YAK_DATA_S3_VERSION_KEY' => (string) $config->versionKey,
            ];
            $script = (string) file_get_contents(resource_path('scripts/dataset-s3.sh'));
        }

        $environment = $secrets->environmentFile($plain);

        if ($this->state($sandbox) !== DatasetUnitState::Lost) {
            return;
        }

        $folder = self::FOLDER;
        $this->must('write command', $this->asRoot($sandbox, ['sh', '-c', "install -d -m 755 {$folder} && cat > {$folder}/command && chmod 644 {$folder}/command"]), (string) $script);
        try {
            $this->must('write environment', $this->asRoot($sandbox, ['sh', '-c', "install -d -m 755 {$folder} && umask 077 && cat > {$folder}/environment && chmod 600 {$folder}/environment"]), $environment);

            $this->must('start download', $this->asRoot($sandbox, [
                'systemd-run', '--unit=' . self::UNIT, '--remain-after-exit',
                '-p', 'User=yak',
                '-p', 'WorkingDirectory=' . ($config->isCommand() ? IncusSandboxManager::workspacePath() : '/tmp'),
                '-p', "EnvironmentFile={$folder}/environment",
                '-p', 'RuntimeMaxSec=' . (int) config('yak.datasets.fetch_timeout_minutes') * 60,
                '-p', 'StandardOutput=append:' . self::LOG,
                '-p', 'StandardError=append:' . self::LOG,
                ...($config->isCommand() ? ['bash', '-l'] : ['bash']), "{$folder}/command",
            ]));
        } catch (DatasetCommandFailed $failure) {
            throw new DatasetCommandFailed($secrets->redact($failure->getMessage()), $failure->getCode());
        }
    }

    /**
     * @throws DatasetCommandFailed when Incus or systemd gives no answer, so the caller asks again later
     */
    public function state(string $sandbox): DatasetUnitState
    {
        $result = $this->process($this->asRoot($sandbox, ['systemctl', 'show', self::UNIT, '--property=LoadState,ActiveState,SubState,Result']));

        if ($result->failed()) {
            return $this->isGone($result) ? DatasetUnitState::Lost : throw $this->failure('read download state', $result);
        }

        $properties = [];
        foreach (explode("\n", $result->output()) as $line) {
            if (str_contains($line, '=')) {
                [$name, $value] = explode('=', $line, 2);
                $properties[$name] = $value;
            }
        }

        if (! isset($properties['LoadState'], $properties['ActiveState'], $properties['SubState'], $properties['Result'])) {
            throw $this->failure('read download state', $result);
        }

        return match (true) {
            $properties['LoadState'] === 'not-found' => DatasetUnitState::Lost,
            $properties['ActiveState'] === 'failed' => $properties['Result'] === 'timeout' ? DatasetUnitState::TimedOut : DatasetUnitState::Failed,
            $properties['ActiveState'] === 'active' && $properties['SubState'] === 'exited' => DatasetUnitState::Succeeded,
            in_array($properties['ActiveState'], ['active', 'activating', 'deactivating'], true) => DatasetUnitState::Running,
            default => DatasetUnitState::Lost,
        };
    }

    /**
     * The last 4,000 characters of the download's output, with the login values replaced.
     * Redaction runs on the whole text read, before the cut.
     */
    public function outputTail(string $sandbox, DatasetSecrets $secrets): string
    {
        $result = $this->process($this->asRoot($sandbox, ['tail', '-c', (string) self::TAIL_BYTES, self::LOG]));

        if ($result->failed()) {
            return str_contains($result->errorOutput(), 'No such file') ? '' : throw $this->failure('read download output', $result, $secrets);
        }

        $text = mb_scrub($result->output(), 'UTF-8');
        $text = (string) preg_replace('/[\x00-\x08\x0B-\x1F\x7F]/', '', $text);

        return ltrim(mb_substr($secrets->redact($text), -self::TAIL_CHARACTERS));
    }

    /**
     * A hash of every file's path, size and time, or null for an empty volume.
     * Records end in NUL so a file name with a line break or tab cannot blur two entries.
     */
    public function fingerprint(string $sandbox): ?string
    {
        $listing = 'set -o pipefail; find ' . self::VOLUME_PATH . " -mindepth 1 ! -type d -printf '%P\\t%s\\t%T@\\0' | LC_ALL=C sort -z | sha256sum";
        $result = $this->must('fingerprint', $this->asRoot($sandbox, ['bash', '-c', $listing]), timeout: self::FINGERPRINT_TIMEOUT);

        $hash = strtok($result->output(), ' ');

        if (! is_string($hash) || preg_match('/\A[0-9a-f]{64}\z/', $hash) !== 1) {
            throw $this->failure('fingerprint', $result);
        }

        return $hash === hash('sha256', '') ? null : $hash;
    }

    /**
     * Stops the container so its files are on disk: a clean stop for 60 seconds, then a forced one.
     * A container that is gone or already stopped is fine.
     */
    public function stop(string $sandbox): void
    {
        $graceful = $this->process(['incus', 'stop', $sandbox, '--timeout', (string) self::STOP_SECONDS], timeout: self::STOP_SECONDS + 30);

        if ($graceful->successful() || $this->isStopped($graceful)) {
            return;
        }

        $forced = $this->process(['incus', 'stop', $sandbox, '--force'], timeout: self::STOP_SECONDS);

        if ($forced->failed() && ! $this->isStopped($forced)) {
            throw $this->failure('stop', $forced);
        }
    }

    /**
     * Deletes the container, which frees the volume. Safe when it does not exist.
     */
    public function remove(string $sandbox): void
    {
        $result = $this->process(['incus', 'delete', '--force', $sandbox], timeout: 300);

        if ($result->failed() && ! str_contains($result->errorOutput(), 'Instance not found')) {
            throw $this->failure('delete', $result);
        }
    }

    private function limit(string $sandbox): void
    {
        $this->must('set limits', ['incus', 'config', 'set', $sandbox, 'limits.cpu=' . (int) config('yak.sandbox.cpu_limit', 4), 'limits.memory=' . config('yak.sandbox.memory_limit', '8GB')]);
        $disk = $this->process(['incus', 'config', 'device', 'set', $sandbox, 'root', 'size=' . config('yak.sandbox.disk_limit', '30GB')]);

        if ($disk->failed()) {
            Log::channel('yak')->warning('The data sandbox has no root size limit', ['sandbox' => $sandbox, 'error' => $this->volumes->scrub(trim($disk->errorOutput()))]);
        }
    }

    private function waitUntilReady(string $sandbox): void
    {
        $timeout = (int) config('yak.sandbox.ready_timeout_seconds', 60);

        for ($attempt = 0; $attempt < $timeout; $attempt++) {
            $probe = $this->process(['incus', 'exec', $sandbox, '--', 'systemctl', 'is-system-running'], timeout: 10);

            if (in_array(trim($probe->output()), ['running', 'degraded'], true)) {
                return;
            }

            Sleep::for(1)->second();
        }

        throw DatasetCommandFailed::for('start', 0, "The data sandbox was not ready within {$timeout}s.");
    }

    private function checkOut(string $sandbox, Repository $repository, bool $isPublic): string
    {
        if (empty($repository->git_url)) {
            throw DatasetCommandFailed::for('check out', 0, "Repository {$repository->slug} has no git_url.");
        }

        $workspace = IncusSandboxManager::workspacePath();
        $this->must('own workspace', $this->asRoot($sandbox, ['chown', '-R', 'yak:yak', $workspace]), timeout: 120);

        if (! $isPublic) {
            $this->sandboxes->injectGitCredentials($sandbox, $repository, needsWrite: false);
        }

        try {
            $result = $this->must('check out', $this->asYak($sandbox, [
                'sh', '-c', self::CHECKOUT, 'sh', (string) $repository->git_url, (string) $repository->default_branch, $workspace,
            ]), timeout: 600);
        } catch (Throwable $failure) {
            $this->process($this->asYak($sandbox, ['sh', '-c', self::CLEAR_CREDENTIALS]));

            throw $failure;
        }

        $this->must('clear git credentials', $this->asYak($sandbox, ['sh', '-c', self::CLEAR_CREDENTIALS]));

        $commit = trim($result->output());

        if (preg_match('/\A[0-9a-f]{40,64}\z/', $commit) !== 1) {
            throw $this->failure('check out', $result);
        }

        return $commit;
    }

    /**
     * @param  list<string>  $command
     * @return list<string>
     */
    private function asRoot(string $sandbox, array $command): array
    {
        return ['incus', 'exec', $sandbox, '--', ...$command];
    }

    /**
     * @param  list<string>  $command
     * @return list<string>
     */
    private function asYak(string $sandbox, array $command): array
    {
        return ['incus', 'exec', $sandbox, '--env', 'HOME=/home/yak', '--', 'setpriv', '--reuid=yak', '--regid=yak', '--init-groups', '--', ...$command];
    }

    /**
     * @param  list<string>  $command
     */
    private function process(array $command, #[\SensitiveParameter] ?string $input = null, int $timeout = self::QUERY_TIMEOUT): ProcessResult
    {
        try {
            return Process::timeout($timeout)->input($input ?? '')->run($command);
        } catch (ProcessTimedOutException) {
            return Process::result('', 'The command timed out.', self::TIMED_OUT);
        }
    }

    /**
     * @param  list<string>  $command
     */
    private function must(string $operation, array $command, #[\SensitiveParameter] ?string $input = null, int $timeout = self::QUERY_TIMEOUT): ProcessResult
    {
        $result = $this->process($command, $input, $timeout);

        return $result->successful() ? $result : throw $this->failure($operation, $result);
    }

    private function failure(string $operation, ProcessResult $result, ?DatasetSecrets $secrets = null): DatasetCommandFailed
    {
        $stderr = $this->volumes->scrub($result->errorOutput());

        return DatasetCommandFailed::for($operation, (int) $result->exitCode(), $secrets?->redact($stderr) ?? $stderr);
    }

    private function isGone(ProcessResult $result): bool
    {
        return str_contains($result->errorOutput(), 'Instance is not running') || str_contains($result->errorOutput(), 'Instance not found');
    }

    private function isStopped(ProcessResult $result): bool
    {
        return str_contains($result->errorOutput(), 'already stopped') || str_contains($result->errorOutput(), 'Instance not found');
    }
}
