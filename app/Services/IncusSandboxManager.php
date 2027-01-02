<?php

namespace App\Services;

use App\Channels\GitHub\AppService as GitHubAppService;
use App\Contracts\SandboxShell;
use App\DataTransferObjects\SandboxReference;
use App\DataTransferObjects\TemplateSnapshotRef;
use App\Enums\DeploymentStatus;
use App\Enums\TaskStatus;
use App\Exceptions\SandboxCommandFailed;
use App\Exceptions\SandboxNotCreated;
use App\Jobs\Deployments\RebuildRepositoryDeploymentsJob;
use App\Models\BranchDeployment;
use App\Models\Repository;
use App\Models\YakTask;
use App\Services\Plugins\SandboxPluginBundle;
use App\Services\Sandboxes\SandboxServers;
use App\Services\Sandboxes\TemplateCopies;
use App\Services\Sandboxes\TemplateCopyQueue;
use App\Services\Threads\PublicRepos\RepositoryReach;
use Closure;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Process\ProcessResult as ProcessResultOf;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use RuntimeException;
use Symfony\Component\Process\Exception\ProcessSignaledException;
use Throwable;

/**
 * Manages Incus system containers for sandboxed task execution.
 *
 * Each task gets its own Incus container cloned from a per-repo snapshot.
 * Containers have their own Docker daemon, network namespace, and filesystem
 * via ZFS copy-on-write — providing full isolation from the yak host.
 */
class IncusSandboxManager implements SandboxShell
{
    /**
     * Wall-clock ceiling for incus commands that move real data — `copy`,
     * `snapshot create`, `config device add`. Cloning a fully provisioned
     * repo template is fast on ZFS but not instant, and Laravel's Process
     * facade defaults to a 60s timeout that these routinely blow past.
     */
    private const EXEC_TIMEOUT = 600;

    /**
     * Removes what injectGitCredentials writes for the `yak` user (the git helper and the gh token file), then
     * proves both are gone: `git config --get-all` must answer 1 (no such key); any other status is an error.
     */
    public const string CLEAR_CREDENTIALS = <<<'SH'
        git config --global --unset-all credential.https://github.com.helper
        rm -f /home/yak/.config/yak/gh-token
        git config --global --get-all credential.https://github.com.helper >/dev/null 2>&1
        [ "$?" -eq 1 ] && [ ! -e /home/yak/.config/yak/gh-token ]
        SH;

    /**
     * How long to let a container shut down cleanly before killing it.
     * `incus stop` defaults to `--timeout -1` (wait forever), so this has
     * to be bounded on our side or the shutdown of a container holding a
     * stuck dev server hangs until the Process facade throws.
     */
    private const STOP_TIMEOUT = 60;

    /** Ceiling for `incus delete`, which unwinds ZFS datasets. */
    private const DELETE_TIMEOUT = 300;

    private const PAUSED_DELETE_TIMEOUT = 10;

    /** Ceiling for a single readiness probe inside a booting container. */
    private const PROBE_TIMEOUT = 10;

    /** Ceiling for cheap metadata reads — `list`, `info`, `config`, `file push`. */
    private const QUERY_TIMEOUT = 30;

    /** Another server decides how much Incus writes back. */
    private const ERROR_MAX_LENGTH = 10_000;

    /**
     * Create a sandbox container for a task, cloned from the repo's snapshot.
     *
     * If the repo has a sandbox snapshot, clones from it (instant CoW).
     * Otherwise, clones from the base template. `$isLimited` carries the answer the caller
     * already acted on; it defaults to the visibility of the repository. `$source` is a stopped sandbox on the main
     * server to clone in place of the template.
     */
    public function create(YakTask $task, Repository $repository, ?bool $isLimited = null, string $server = SandboxReference::LOCAL, ?string $source = null): string
    {
        app(SandboxServers::class)->assertReachable($server);

        // Saved before the copy, so a job killed in the middle leaves a sandbox that can be found.
        $task->forceFill(['sandbox_host' => $server])->saveQuietly();

        $containerName = $this->containerName($task);
        $this->createContainer($containerName, $repository, $isLimited ?? $repository->isPublicOnGitHub(), ['task_id' => $task->id], $source);

        return $containerName;
    }

    /**
     * Clones the repository's snapshot into a running container of the given name, for work that has no task of its
     * own (the script step of an automation). A limited container never holds the shared variables and files.
     * On a server other than the main one it clones from that server's template copy.
     *
     * @param  array<string, mixed>  $logContext
     *
     * @throws SandboxCommandFailed when such a server has no usable copy, or the sandbox cannot be made there
     */
    public function createContainer(string $containerName, Repository $repository, bool $isLimited, array $logContext = [], ?string $builtSource = null): void
    {
        $server = SandboxReference::parse($containerName)->server;
        app(SandboxServers::class)->assertReachable($server);

        try {
            // Self-heal: reclaim any stale container left behind by a prior
            // attempt. Without this, a retry after a worker hard-kill hits
            // `incus copy` with an "already exists" error.
            if ($this->containerExists($containerName)) {
                Log::channel('yak')->warning('Reclaiming stale sandbox before create', [
                    'container' => $containerName,
                    ...$logContext,
                ]);
                $this->destroy($containerName);
            }
        } catch (Throwable $exception) {
            throw $this->creationFailure($server, $containerName, $exception);
        }

        $this->cloneTemplate($containerName, $repository, $isLimited, function (string $source) use ($containerName, $logContext, $builtSource): void {
            $source = $builtSource ?? $source;

            Log::channel('yak')->info('Creating sandbox container', [
                'container' => $containerName,
                'source' => $source,
                ...$logContext,
            ]);

            // Clone from snapshot (instant with ZFS CoW)
            $this->exec("incus copy {$source} {$containerName}");
        }, function () use ($containerName, $isLimited): void {
            // Apply resource limits
            $this->configureResources($containerName);

            // A sandbox of a public repo never holds the shared variables and files, not even
            // those a template or snapshot carried over from before. Removed while stopped,
            // so nothing at boot can read them.
            if ($isLimited) {
                $this->removePrivateAccess($containerName);
            } else {
                // Forward opted-in env vars (NODE_AUTH_TOKEN, NPM_TOKEN, etc.)
                // into the container so every `incus exec` process — ours and
                // any the agent spawns — sees them.
                $this->configureEnvironment($containerName);
            }

            // Start the container
            $this->exec("incus start {$containerName}");

            // Wait for the container to be ready (systemd + Docker daemon)
            $this->waitForReady($containerName);

            // Hot-push the host's current yak-browser bundle so walkthrough
            // tasks pick up new builds without rebuilding the Incus base image.
            $this->pushYakBrowser($containerName);
            $this->pushPlugins($containerName);

            if (! $isLimited) {
                // Push MCP config if configured
                $this->pushMcpConfig($containerName);

                // Push Docker registry auth so `docker pull` inside the sandbox
                // can fetch images from private registries without rebuilding locally.
                $this->pushDockerConfig($containerName);
            }

            // Normalize /workspace ownership so every git operation — whether
            // run by the agent or by job code — sees a consistently yak-owned
            // tree. Legacy templates were built with `git clone` as root, which
            // left `.git` root-owned and tripped git's dubious-ownership check.
            $this->run(
                $containerName,
                'chown -R yak:yak ' . escapeshellarg(self::workspacePath()),
                timeout: 30,
                asRoot: true,
            );

            $this->installGlobalGitIgnore($containerName);
        });

        Log::channel('yak')->info('Sandbox container ready', [
            'container' => $containerName,
            ...$logContext,
        ]);
    }

    /**
     * Clones the repository's template with `$clone`, then lets `$prepare` work on the new container. On a server other
     * than the main one the template is that server's copy, and a container of a copy that changed during the clone is
     * deleted before anything starts in it.
     *
     * @param  Closure(string): void  $clone  Gets the source. When it throws SandboxNotCreated it made nothing, and whatever has the name stays.
     * @param  (Closure(): void)|null  $prepare
     * @return string the source of the clone
     */
    public function cloneTemplate(string $containerName, Repository $repository, bool $isLimited, Closure $clone, ?Closure $prepare = null): string
    {
        $server = SandboxReference::parse($containerName)->server;

        try {
            $source = $this->sourceOn($server, $repository, $isLimited);

            try {
                $clone($source);
            } catch (Throwable $exception) {
                // A server that hangs gets no second command; the sweep removes the half copy later.
                if ($server !== SandboxReference::LOCAL && ! $exception instanceof SandboxNotCreated && ! $this->isTimeout($exception)) {
                    rescue(fn () => $this->destroy($containerName));
                }

                throw $exception;
            }
        } catch (Throwable $exception) {
            throw $this->creationFailure($server, $containerName, $exception);
        }

        // A container this call just copied is destroyed when anything after the copy fails, so a failed
        // removal never leaves a copy that holds private access.
        try {
            // The copy can be revoked while Incus clones it, for example when the repository becomes public,
            // so ask again before anything starts or gets a secret.
            if ($server !== SandboxReference::LOCAL && $this->sourceOn($server, $repository, $isLimited) !== $source) {
                throw new SandboxNotCreated("The template copy on {$server} changed during the clone.", isServerFault: false, isCopyGone: true);
            }

            if ($prepare !== null) {
                $prepare();
            }
        } catch (Throwable $exception) {
            // Guarded on another server, where a failed delete would replace the real error. One that hangs gets
            // no delete, which would hang as well: the sweep removes the sandbox later.
            if ($server === SandboxReference::LOCAL) {
                $this->destroy($containerName);
            } elseif (! $this->isTimeout($exception)) {
                rescue(fn () => $this->destroy($containerName));
            }

            throw $this->creationFailure($server, $containerName, $exception);
        }

        return $source;
    }

    /**
     * What a sandbox of the repository clones from on the server.
     *
     * @throws SandboxNotCreated when another server has no usable copy, or may not hold a sandbox with private access
     */
    public function sourceOn(string $server, Repository $repository, bool $isLimited): string
    {
        return $server === SandboxReference::LOCAL ? $this->resolveSource($repository) : $this->copySource($repository, $server, $isLimited);
    }

    /** @throws SandboxNotCreated */
    private function copySource(Repository $repository, string $server, bool $isLimited): string
    {
        // The caller decided from a model that can be stale, and the shared variables never follow a public repo.
        if (! $isLimited && Repository::query()->withoutVisibilityScope()->find($repository->id)?->isPublicOnGitHub()) {
            throw new SandboxNotCreated("{$repository->slug} is public now, so it gets no sandbox with private access.", isServerFault: false);
        }

        // Resolved here, because TemplateCopies takes this manager in its constructor.
        return app(TemplateCopies::class)->sourceFor($repository, $server)
            ?? throw new SandboxNotCreated("No template copy of {$repository->slug} is ready on {$server}.", isServerFault: false, isCopyGone: true);
    }

    /** A person can read the message, so what Incus wrote on another server stays in the log and the previous exception. */
    private function creationFailure(string $server, string $containerName, Throwable $exception): Throwable
    {
        if ($server === SandboxReference::LOCAL || ($exception instanceof SandboxNotCreated && ! $exception->isServerFault)) {
            return $exception;
        }

        Log::channel('yak')->warning('Could not make a sandbox', [
            'container' => $containerName,
            'error' => mb_substr(($exception->getPrevious() ?? $exception)->getMessage(), 0, self::ERROR_MAX_LENGTH),
        ]);

        return new SandboxNotCreated(
            "The sandbox could not be made on {$server}.",
            isTimeout: $this->isTimeout($exception),
            previous: $exception,
        );
    }

    private function isTimeout(Throwable $exception): bool
    {
        return $exception instanceof ProcessTimedOutException || ($exception instanceof SandboxNotCreated && $exception->isTimeout);
    }

    /**
     * Execute a command inside a sandbox container.
     *
     * Commands run as the `yak` user by default so file ownership stays
     * consistent with the agent (which also runs as yak). Set `asRoot: true`
     * for the rare privileged operations (chown of pushed files, etc.).
     *
     * Returns the raw process result for callers that need stdout/stderr.
     * `$env` reaches the command as `incus exec --env` flags, so values never
     * appear in the shell command string.
     *
     * @param  array<string, string>  $env
     */
    public function run(string $containerName, string $command, ?int $timeout = null, bool $asRoot = false, ?string $input = null, ?callable $output = null, array $env = []): ProcessResult
    {
        $cmd = $this->buildExecCommand($containerName, $command, $asRoot, $env);

        $process = Process::timeout($timeout ?? 600);

        if ($input !== null) {
            $process = $process->input($input);
        }

        // The optional `$output` callback receives ('out'|'err', $chunk)
        // for each stdout/stderr buffer flush — used by deployment refresh
        // to stream live progress into deployment_logs while long-running
        // builds (docker build, composer install, etc.) are still running.
        // A signal from outside (a stop of the host or the container) ends the client like any failed command,
        // with exit code 128 + signal, so callers mark the step failed instead of losing it to an exception.
        try {
            return $output !== null
                ? $process->run($cmd, $output)
                : $process->run($cmd);
        } catch (ProcessSignaledException $e) {
            return new ProcessResultOf($e->getProcess());
        }
    }

    /**
     * Execute a command inside a sandbox using proc_open for streaming.
     *
     * Defaults to running as the `yak` user (see `run()` for rationale).
     *
     * Returns the proc_open resource and pipes for line-by-line streaming.
     *
     * @return array{resource, array<int, resource>}
     */
    public function streamExec(string $containerName, string $command, bool $asRoot = false): array
    {
        $argv = $this->buildExecArgv($containerName, $command, $asRoot);

        $descriptors = [
            0 => ['pipe', 'r'],  // stdin
            1 => ['pipe', 'w'],  // stdout
            2 => ['pipe', 'w'],  // stderr
        ];

        // Array-form proc_open avoids `/bin/sh -c ...`: PHP execs incus
        // directly as its child. Without this, proc_terminate targets
        // the shell wrapper, leaves the real `incus` running as an
        // orphan, and proc_close blocks the worker past the queue's
        // visibility timeout.
        $process = proc_open($argv, $descriptors, $pipes);

        if (! is_resource($process)) {
            throw new RuntimeException("Failed to start process in sandbox {$containerName}");
        }

        return [$process, $pipes];
    }

    /**
     * Workspace mount point inside every sandbox container.
     *
     * Single source of truth for the path that callers use to scope
     * `cd …` / `git -C` operations. Static so non-sandbox-holding code
     * (e.g. agent runners that only have a YakTask in scope) can read
     * it without resolving the manager from the container.
     */
    public static function workspacePath(): string
    {
        return (string) config('yak.sandbox.workspace_path', '/workspace');
    }

    /**
     * Set the git author (Yak unless given) and Yak as the committer globally inside the sandbox.
     *
     * Required by jobs that produce commits in-sandbox. Read-only callers
     * (fetch/checkout) don't need this — call {@see injectGitCredentials}
     * alone instead.
     *
     * @param  array{0: string, 1: string}|null  $author  name and email
     */
    public function configureGitIdentity(string $containerName, ?array $author = null): void
    {
        $gitName = config('yak.git_user_name', 'Yak');
        $gitEmail = config('yak.git_user_email', 'yak@noreply.github.com');

        [$authorName, $authorEmail] = $author ?? [$gitName, $gitEmail];

        $result = $this->run($containerName, implode(' && ', [
            'git config --global user.name ' . escapeshellarg($authorName),
            'git config --global user.email ' . escapeshellarg($authorEmail),
            'git config --global committer.name ' . escapeshellarg($gitName),
            'git config --global committer.email ' . escapeshellarg($gitEmail),
        ]), timeout: 10);

        if ($result->failed()) {
            Log::channel('yak')->warning('Could not set the commit author in the sandbox', ['container' => $containerName, 'error' => trim($result->errorOutput())]);
        }
    }

    /**
     * Inject a fresh GitHub App installation token into the sandbox as a
     * git credential helper for github.com. Both the git token and the agent's
     * `gh` token reach what {@see RepositoryReach::namesFor()} allows: a public
     * repository gets its own name only, so its sandbox holds no access to private
     * repositories, and a private repository gets every non-public repository, so
     * its installs can fetch private git dependencies and submodules. A repository
     * the installation cannot reach gets no token and is cloned without credentials.
     *
     * Tokens TTL out after ~1 hour, so callers should re-invoke this
     * before each git network operation rather than relying on the
     * helper baked in at template-build time.
     *
     * No-op when no installation_id is configured (e.g. local dev). A caller that does not push gets contents read and no
     * workflows permission: with write access, code in the sandbox could push to another repository past its co-owners.
     */
    public function injectGitCredentials(string $containerName, Repository $repository, bool $needsWrite = true): void
    {
        $installationId = Repository::installationIdFor($repository->slug);

        if ($installationId === 0) {
            return;
        }

        $github = app(GitHubAppService::class);
        $reach = new RepositoryReach($github, $installationId);
        $names = $reach->namesFor($repository);

        if ($names === []) {
            $this->run($containerName, 'git config --global --unset-all credential.https://github.com.helper || true', timeout: 10);
        } else {
            $permissions = ['contents' => $needsWrite ? 'write' : 'read', 'metadata' => 'read'];

            if ($needsWrite && ($github->installationPermissions($installationId)['workflows'] ?? null) === 'write') {
                $permissions['workflows'] = 'write';
            }

            $token = $github->getScopedInstallationToken($installationId, $names, $permissions);

            $this->run(
                $containerName,
                // From standard input: an error of a command holds its command line, never its input.
                'git config --global --replace-all credential.https://github.com.helper "$(cat)"',
                timeout: 10,
                input: "!f() { echo \"protocol=https\nhost=github.com\nusername=x-access-token\npassword={$token}\"; }; f",
            );
        }

        try {
            $this->installAgentGhToken($containerName, $installationId, $names);
        } catch (Throwable $e) {
            Log::channel('yak')->warning('Could not give the sandbox the agent gh token', ['container' => $containerName, 'error' => $e->getMessage()]);
            $this->run($containerName, 'rm -f /home/yak/.config/yak/gh-token', timeout: 10);
        }
    }

    /**
     * Give the agent's `gh` CLI the Yak app's agent token (see AppService::getAgentInstallationToken). A wrapper on
     * PATH reads the token file on every call, so a later refresh reaches an
     * agent that is already running. Without a repository to name, the token file goes.
     *
     * @param  list<string>  $repositoryNames
     */
    private function installAgentGhToken(string $containerName, int $installationId, array $repositoryNames): void
    {
        if ($repositoryNames === []) {
            $this->run($containerName, 'rm -f /home/yak/.config/yak/gh-token', timeout: 10);

            return;
        }

        // Root on a runner can read this file, and a runner is trusted less than the main server.
        $token = app(GitHubAppService::class)->getAgentInstallationToken($installationId, $repositoryNames, isReadOnly: ! SandboxReference::parse($containerName)->isLocal());

        $this->run($containerName, 'mkdir -p /home/yak/.config/yak && umask 077 && cat > /home/yak/.config/yak/gh-token', timeout: 10, input: $token);
        $this->installGhWrapper($containerName);
    }

    /** Puts the `gh` wrapper on PATH; it reads the token file on every call. */
    public function installGhWrapper(string $containerName): void
    {
        $this->run(
            $containerName,
            'cat > /usr/local/bin/gh && chmod 755 /usr/local/bin/gh',
            timeout: 10,
            asRoot: true,
            input: self::ghWrapperScript(),
        );
    }

    /**
     * The `gh` wrapper: runs the real CLI with the token file's token and refuses merges, approvals,
     * deletes and changes to the rules of a branch. The refusal only guards against honest mistakes, because the token file is readable. A person's own
     * shell user gets the token Yak placed in their home (see ShellGitHubCredentials) and no refusal: they act as themselves.
     */
    public static function ghWrapperScript(): string
    {
        return <<<'SH'
#!/bin/sh
if id -nG 2>/dev/null | tr ' ' '\n' | grep -qx yakshell; then
    token="$(cat "$HOME/.config/yak/gh-token" 2>/dev/null)"
    [ -z "$token" ] || export GH_TOKEN="$token"
    exec "${YAK_REAL_GH:-/usr/bin/gh}" "$@"
fi
refuse() {
    echo "Yak does not merge or delete with gh. When a person asked for a merge, call the merge_pull_request tool; otherwise a person merges from the pull request menu." >&2
    exit 2
}
refuse_approval() {
    echo "Yak does not approve pull requests. A person reviews and approves." >&2
    exit 2
}
refuse_rules() {
    echo "Yak does not change branch rules or dismiss reviews. A person does that on GitHub." >&2
    exit 2
}
refuse_unread() {
    echo "Yak does not send this request with a body from a file. Pass the query or the fields inline." >&2
    exit 2
}
command=
previous=
for argument in "$@"; do
    case "$previous" in
        -R | --repo) previous= ; continue ;;
    esac
    previous="$argument"
    case "$argument" in
        -*) ;;
        *) command="$command $argument" ;;
    esac
done
case "$command " in
    " pr merge "* | " repo delete "*) refuse ;;
    " pr review "*)
        for argument in "$@"; do
            case "$argument" in
                --approve | --approve=* | -a*) refuse_approval ;;
            esac
        done
        ;;
esac
if [ "$1" = "api" ]; then
    method=
    hasFields=
    hasRefsPath=
    hasRulesPath=
    hasFileBody=
    takesInlineBody=
    hasApproval=
    previous=
    previousArgument=
    for argument in "$@"; do
        case "$argument" in
            */merge | */merges) refuse ;;
            */git/refs/*) hasRefsPath=1 ;;
        esac
        upper="$(printf '%s' "$argument" | tr '[:lower:]' '[:upper:]')"
        # A field can be attached to its flag, as in -fevent=APPROVE.
        field="$upper"
        case "$upper" in
            -F?*) field="${upper#-F}" ;;
            -IF?*) field="${upper#-IF}" ;;
            --FIELD=* | --RAW-FIELD=*) field="${upper#*=}" ;;
        esac
        field="${field#=}"
        endpoint="${upper%%\?*}"
        case "${endpoint%/}" in
            GRAPHQL | /GRAPHQL | HTTPS://*/GRAPHQL) takesInlineBody=1 ;;
            REPOS/*/REVIEWS | /REPOS/*/REVIEWS | HTTPS://*/REVIEWS) takesInlineBody=1 ;;
            REPOS/*/REVIEWS/*/EVENTS | /REPOS/*/REVIEWS/*/EVENTS | HTTPS://*/REVIEWS/*/EVENTS) takesInlineBody=1 ;;
            REPOS/*/DISMISSALS | /REPOS/*/DISMISSALS | HTTPS://*/DISMISSALS) hasRulesPath=1 ;;
            REPOS/*/MERGE | /REPOS/*/MERGE | HTTPS://*/MERGE) refuse ;;
            REPOS/*/MERGES | /REPOS/*/MERGES | HTTPS://*/MERGES) refuse ;;
        esac
        # Only -F and --field read a file for a value that starts with @. After -f it is text, such as an @name.
        case "$argument" in
            -F?* | -iF?* | --field=*) flag=-F ;;
            *) flag="$previousArgument" ;;
        esac
        case "$flag:${field#*=}" in
            -F:@* | -iF:@* | --field:@*) hasFileBody=1 ;;
        esac
        previousArgument="$argument"
        case "$field" in
            QUERY=*MERGEPULLREQUEST* | QUERY=*ENABLEPULLREQUESTAUTOMERGE* | QUERY=*ENQUEUEPULLREQUEST* | QUERY=*MERGEBRANCH*) refuse ;;
            BODY=*) ;;
            EVENT=APPROVE) refuse_approval ;;
            # Any variable of a query can hold the verdict.
            [A-Z_]*=APPROVE) hasApproval=1 ;;
            QUERY=*DISMISSPULLREQUESTREVIEW* | QUERY=*EBRANCHPROTECTIONRULE\(* | QUERY=*EREPOSITORYRULESET\(*) refuse_rules ;;
            QUERY=*ADDPULLREQUESTREVIEW* | QUERY=*SUBMITPULLREQUESTREVIEW*)
                # Only the verdict counts: the text of a review or a reply can say "approve" too.
                case "$(printf '%s' "$field" | tr -d '[:space:]')" in
                    *EVENT:APPROVE* | *EVENT=APPROVE* | *EVENT!=APPROVE*) refuse_approval ;;
                esac
                ;;
            REPOS/*/PROTECTION* | /REPOS/*/PROTECTION* | HTTPS://*/PROTECTION*) hasRulesPath=1 ;;
            REPOS/*/RULESETS* | /REPOS/*/RULESETS* | ORGS/*/RULESETS* | /ORGS/*/RULESETS* | HTTPS://*/RULESETS*) hasRulesPath=1 ;;
        esac
        case "$previous" in
            -X | -IX | --METHOD) method="$upper" ;;
        esac
        case "$upper" in
            --METHOD=*) method="${upper#--METHOD=}" ;;
            -X?* | -IX?*) method="${upper#*X}" ; method="${method#=}" ;;
            --INPUT*) hasFields=1 ; hasFileBody=1 ;;
            -F* | -IF* | --FIELD* | --RAW-FIELD*) hasFields=1 ;;
        esac
        previous="$upper"
    done
    # gh sends a POST when it gets fields and no method.
    [ -n "$method" ] || method="${hasFields:+POST}"
    if [ -n "$takesInlineBody" ] && [ -n "$hasApproval" ]; then
        refuse_approval
    fi
    if [ -n "$takesInlineBody" ] && [ -n "$hasFileBody" ]; then
        refuse_unread
    fi
    if [ "$method" = DELETE ] && [ -n "$hasRefsPath" ]; then
        refuse
    fi
    if [ -n "$hasRulesPath" ] && [ -n "$method" ] && [ "$method" != GET ]; then
        refuse_rules
    fi
fi
GH_TOKEN="$(cat /home/yak/.config/yak/gh-token 2>/dev/null)" exec "${YAK_REAL_GH:-/usr/bin/gh}" "$@"

SH;
    }

    /**
     * Pull a file from a sandbox container to the host.
     *
     * The remote path is part of an incus argument like `task-1/foo` so it
     * must be appended (after a slash) to the container name in a single
     * escapeshellarg() call.
     */
    public function pullFile(string $containerName, string $remotePath, string $localPath): void
    {
        $this->exec(sprintf(
            'incus file pull %s %s',
            escapeshellarg($containerName . $remotePath),
            escapeshellarg($localPath),
        ));
    }

    /**
     * Pull a directory recursively from a sandbox container.
     */
    public function pullDirectory(string $containerName, string $remotePath, string $localPath): void
    {
        if (! is_dir($localPath)) {
            mkdir($localPath, 0755, true);
        }

        $this->exec(sprintf(
            'incus file pull -r %s %s',
            escapeshellarg($containerName . $remotePath),
            escapeshellarg($localPath),
        ));
    }

    /**
     * Push a file into a sandbox container.
     */
    public function pushFile(string $containerName, string $localPath, string $remotePath): void
    {
        $this->exec(sprintf(
            'incus file push %s %s',
            escapeshellarg($localPath),
            escapeshellarg($containerName . $remotePath),
        ));
    }

    /**
     * Check if a file exists inside a sandbox container.
     */
    public function fileExists(string $containerName, string $path): bool
    {
        $result = $this->run($containerName, 'test -e ' . escapeshellarg($path), timeout: 10);

        return $result->exitCode() === 0;
    }

    /**
     * Create a snapshot of a container for future task cloning.
     *
     * Called after a successful setup task to preserve the prepared state.
     */
    public function snapshot(string $containerName, string $snapshotName): void
    {
        Log::channel('yak')->info('Creating sandbox snapshot', [
            'container' => $containerName,
            'snapshot' => $snapshotName,
        ]);

        // Stop the container before snapshotting for a clean state
        $this->stopBeforeCapture($containerName);

        // Delete existing snapshot if present (idempotent re-snapshot)
        Process::timeout(self::DELETE_TIMEOUT)->run("incus snapshot delete {$containerName} {$snapshotName} 2>/dev/null");

        $this->exec("incus snapshot create {$containerName} {$snapshotName}");

        Log::channel('yak')->info('Sandbox snapshot created', [
            'container' => $containerName,
            'snapshot' => $snapshotName,
        ]);
    }

    /**
     * Promote a task container to a repo template with a snapshot.
     *
     * After setup completes, this converts the task's sandbox into the
     * repo's reusable template. Future tasks clone from this snapshot.
     */
    public function promoteToTemplate(string $containerName, Repository $repository): string
    {
        $templateName = $this->templateName($repository);
        $newVersion = max((int) ($repository->current_template_version ?? 0), 0) + 1;
        $snapshotName = "ready-v{$newVersion}";

        // A copy of the template goes to every sandbox server, and these tokens live for an hour.
        $cleared = $this->run($containerName, self::CLEAR_CREDENTIALS, timeout: self::QUERY_TIMEOUT);

        if ($cleared->failed()) {
            throw new RuntimeException("Could not remove the GitHub credentials from {$containerName}: {$cleared->errorOutput()}");
        }

        // Delete old template if it exists
        Process::timeout(self::DELETE_TIMEOUT)->run("incus delete {$templateName} --force 2>/dev/null");

        // Stop the task container
        $this->stopBeforeCapture($containerName);

        // `incus copy` carries instance-local devices and config to the
        // copy. Strip the shared claude credential mount and its idmap
        // before promoting, so the template (and every sandbox cloned from
        // it) doesn't inherit a live read/write mount of the host's
        // ~/.claude. The container is stopped and about to be destroyed,
        // so this is safe; best-effort since a container that never had
        // the device/idmap must not fail the promotion.
        Process::timeout(self::QUERY_TIMEOUT)->run("incus config device remove {$containerName} claude 2>/dev/null");
        Process::timeout(self::QUERY_TIMEOUT)->run("incus config unset {$containerName} raw.idmap 2>/dev/null");

        // Copy task container as the new template
        $this->exec("incus copy {$containerName} {$templateName}");

        // Snapshot the template with the versioned snapshot name
        $this->exec("incus snapshot create {$templateName} {$snapshotName}");

        $ref = new TemplateSnapshotRef($repository->slug, $newVersion);

        // Stamp the repo with the yak-base version the template inherits
        // from. A later bump to config('yak.sandbox.base_version') will
        // trigger ensureTemplateVersionCurrent() to invalidate this template.
        $repository->update([
            'sandbox_base_version' => (int) config('yak.sandbox.base_version', 1),
            'sandbox_base_extras_hash' => (string) config('yak.sandbox.base_extras_hash', ''),
            'current_template_version' => $newVersion,
        ]);

        Log::channel('yak')->info('Promoted sandbox to repo template', [
            'source' => $containerName,
            'template' => $templateName,
            'snapshot' => $snapshotName,
            'base_version' => $repository->sandbox_base_version,
            'template_version' => $newVersion,
        ]);

        // IMPORTANT: `sandbox_snapshot` must now hold the versioned ref, so
        // `resolveSource()` keeps working for the task-sandbox clone path.
        $repository->update(['sandbox_snapshot' => $ref->name()]);

        // Rebuild any non-destroyed deployments still pinned to an older
        // template_version. Until they're rebased, the prior template's
        // ZFS dataset is held alive under incus-pool/deleted/, since
        // ZFS clones reference the parent's @copy snapshot.
        $hasStaleClones = BranchDeployment::query()
            ->where('repository_id', $repository->id)
            ->whereNotIn('status', [
                DeploymentStatus::Destroyed->value,
                DeploymentStatus::Destroying->value,
            ])
            ->where('template_version', '<', $newVersion)
            ->exists();

        if ($hasStaleClones) {
            RebuildRepositoryDeploymentsJob::dispatch($repository->id);
        }

        return $ref->name();
    }

    /**
     * Destroy a sandbox container and free its resources.
     */
    public function destroy(string $containerName): void
    {
        Log::channel('yak')->info('Destroying sandbox container', [
            'container' => $containerName,
        ]);

        $server = SandboxReference::parse($containerName)->server;

        $servers = app(SandboxServers::class);

        // Best effort: a server that does not answer keeps its sandbox until cleanupStale() finds it again.
        if (! $servers->isReachable($server)) {
            Log::channel('yak')->warning('Skipped destroying a sandbox on a server that does not answer', [
                'container' => $containerName,
                'server' => $server,
            ]);

            return;
        }

        // Force stop + delete in one shot (ignore errors for already-stopped containers). Incus on a paused server can
        // hang, and a person who cancels waits for this. A delete that Incus took goes on after the time limit.
        Process::timeout($servers->isPaused($server) ? self::PAUSED_DELETE_TIMEOUT : self::DELETE_TIMEOUT)->run("incus delete {$containerName} --force 2>/dev/null");
    }

    /**
     * Check if a repo has a sandbox snapshot ready for cloning.
     */
    public function hasSnapshot(Repository $repository): bool
    {
        $templateName = $this->templateName($repository);
        $snapshotName = (string) config('yak.sandbox.snapshot_name', 'ready');

        $result = Process::timeout(self::QUERY_TIMEOUT)->run("incus snapshot list {$templateName} --format csv 2>/dev/null");

        if ($result->exitCode() !== 0) {
            return false;
        }

        return in_array($snapshotName, self::snapshotNames($result->output()), true);
    }

    /**
     * The snapshot names in `incus snapshot list --format csv` output, one per row's first
     * column, so `ready-v3` never counts as `ready`.
     *
     * @return list<string>
     */
    private static function snapshotNames(string $csv): array
    {
        return array_values(array_filter(array_map(
            fn (string $row): string => trim(explode(',', $row)[0], " \t\""),
            explode("\n", $csv),
        )));
    }

    /**
     * Deletes the repository's template container, if one exists, without touching the
     * repository row. Its copies on other servers go too.
     */
    public function destroyTemplate(Repository $repository): void
    {
        // First, so no copy counts as ready while or after the template goes.
        app(TemplateCopies::class)->revoke($repository);

        Process::timeout(self::DELETE_TIMEOUT)->run("incus delete {$this->templateName($repository)} --force 2>/dev/null");

        rescue(fn () => app(TemplateCopyQueue::class)->deletesEverywhere());
    }

    /**
     * Generate the container name for a task.
     */
    public function containerName(YakTask $task): string
    {
        // Incus names: lowercase alphanumeric and hyphens, max 63 chars
        $sanitized = (string) preg_replace('/[^a-z0-9-]/', '-', strtolower("task-{$task->id}"));
        $sanitized = (string) preg_replace('/-{2,}/', '-', $sanitized);

        return (string) new SandboxReference($task->sandbox_host ?: SandboxReference::LOCAL, trim($sanitized, '-'));
    }

    /**
     * Generate the template container name for a repository.
     */
    public function templateName(Repository $repository): string
    {
        $sanitized = (string) preg_replace('/[^a-z0-9-]/', '-', strtolower("yak-tpl-{$repository->slug}"));
        $sanitized = (string) preg_replace('/-{2,}/', '-', $sanitized);

        return trim($sanitized, '-');
    }

    /**
     * Delete leftover task and deployment sandbox containers.
     *
     * Covers these cases:
     *  - stopped or running task-N containers whose YakTask is over, is
     *    gone, or names another server (a worker was killed, or the task
     *    moved on while its server did not answer)
     *  - deploy-* containers with no matching branch_deployments row
     *    (the row was deleted but DestroyDeploymentJob never ran or
     *    failed mid-way)
     *  - deploy-* containers whose branch_deployments row is Destroyed
     *    (the row finished its lifecycle but the container survived)
     *  - script-* containers of an automation step made more than 15
     *    minutes ago (the job that ran the script was killed)
     */
    public function cleanupStale(): int
    {
        $result = Process::timeout(self::QUERY_TIMEOUT)->run('incus list --format csv -c n,s 2>/dev/null');

        $deleted = 0;

        foreach ($result->exitCode() === 0 ? explode("\n", trim($result->output())) : [] as $line) {
            if ($line === '') {
                continue;
            }

            $parts = explode(',', $line);
            $name = trim($parts[0]);
            $status = trim($parts[1] ?? '');

            if (str_starts_with($name, 'task-')) {
                if (($status === 'STOPPED' || $status === 'RUNNING') && $this->isOrphaned($name, SandboxReference::LOCAL)) {
                    Log::channel('yak')->warning('Cleaning up orphaned sandbox', [
                        'container' => $name,
                    ]);
                    Process::timeout(self::DELETE_TIMEOUT)->run("incus delete {$name} --force");
                    $deleted++;
                }

                continue;
            }

            // A script sandbox lives for one run of a step; its name holds the second it was made in.
            if (preg_match('/^script-(\d+)-/', $name, $matches) === 1 && (int) $matches[1] < now()->subMinutes(15)->getTimestamp()) {
                Process::timeout(self::DELETE_TIMEOUT)->run("incus delete {$name} --force");
                $deleted++;

                continue;
            }

            if (str_starts_with($name, 'deploy-') && $this->isDeploymentOrphan($name)) {
                Log::channel('yak')->warning('Cleaning up orphaned deployment sandbox', [
                    'container' => $name,
                    'status' => $status,
                ]);
                Process::timeout(self::DELETE_TIMEOUT)->run("incus delete {$name} --force");
                $deleted++;
            }
        }

        $servers = app(SandboxServers::class);

        foreach ($servers->names() as $server) {
            if ($server !== SandboxReference::LOCAL && $servers->isReachable($server)) {
                $deleted += $this->cleanupStaleTasksOn($server);
            }
        }

        return $deleted;
    }

    /**
     * Deletes the orphaned task-* containers of a runner server. A runner is less
     * trusted than the main server: only exact task names pass, and no shell runs. A failed listing
     * or delete does not end the pass of the other servers.
     */
    private function cleanupStaleTasksOn(string $server): int
    {
        try {
            $result = Process::timeout(self::QUERY_TIMEOUT)->run(['incus', 'list', "{$server}:", '--format', 'csv', '-c', 'n,s']);
        } catch (Throwable $exception) {
            Log::channel('yak')->warning('Listing the sandboxes of a server failed', ['server' => $server, 'error' => $exception->getMessage()]);

            return 0;
        }

        if ($result->exitCode() !== 0) {
            return 0;
        }

        $deleted = 0;

        foreach (explode("\n", trim($result->output())) as $line) {
            $fields = array_map('trim', explode(',', $line));
            $name = $fields[0];
            $status = $fields[1] ?? '';

            if (! ($status === 'STOPPED' || $status === 'RUNNING') || ! $this->isOrphaned($name, $server)) {
                continue;
            }

            try {
                Process::timeout(self::DELETE_TIMEOUT)->run(['incus', 'delete', "{$server}:{$name}", '--force']);
                $deleted++;
            } catch (ProcessTimedOutException $exception) {
                // A server that hangs would hold up every further delete just as long.
                report($exception);

                break;
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        return $deleted;
    }

    /**
     * Check if a container with the given name exists in Incus.
     */
    public function containerExists(string $containerName): bool
    {
        if (! app(SandboxServers::class)->isReachable(SandboxReference::parse($containerName)->server)) {
            return false;
        }

        $result = Process::timeout(self::QUERY_TIMEOUT)->run('incus info ' . escapeshellarg($containerName));

        return $result->exitCode() === 0;
    }

    /**
     * True when the repo's stored sandbox_base_version and
     * sandbox_base_extras_hash match the current config values. A null hash
     * counts as empty, so templates built before extras existed stay current
     * on an installation without extras.
     *
     * Repos without a template (no sandbox_snapshot) return true so they
     * pass through to the "not set up yet" path in EnsureRepoReady. Repos
     * that DO have a template but a null version predate the versioning
     * system, so they are treated as drifted and re-provisioned on the
     * next task run.
     *
     * A repo that counts as public never uses a template that was not built
     * in a limited sandbox: setup of a template made while its repo was
     * private ran with private access.
     */
    public function isTemplateUpToDate(Repository $repository): bool
    {
        if (empty($repository->sandbox_snapshot)) {
            return true;
        }

        return (int) $repository->sandbox_base_version === (int) config('yak.sandbox.base_version', 1)
            && (string) $repository->sandbox_base_extras_hash === (string) config('yak.sandbox.base_extras_hash', '')
            && ($repository->sandbox_built_limited ?? false) === $repository->isPublicOnGitHub();
    }

    /**
     * Destroy the repo template and reset the repository's sandbox state
     * so the next SetupYakJob can rebuild cleanly from yak-base. Used by
     * the EnsureRepoReady middleware when it detects a base_version drift.
     */
    public function invalidateTemplate(Repository $repository): void
    {
        $templateName = $this->templateName($repository);

        Log::channel('yak')->warning('Invalidating repo template for reprovisioning', [
            'repository' => $repository->slug,
            'template' => $templateName,
            'stored_version' => $repository->sandbox_base_version,
            'current_version' => (int) config('yak.sandbox.base_version', 1),
        ]);

        $this->destroyTemplate($repository);

        $repository->update([
            'sandbox_snapshot' => null,
            'sandbox_base_version' => null,
            'sandbox_base_extras_hash' => null,
            'sandbox_built_limited' => null,
            'setup_status' => 'pending',
        ]);
    }

    /**
     * True when the YakTask of a task-N container on a server is gone, is
     * over, or names another server. A stopped container of a live task on its
     * own server may still be in use (being made, or stopped for a template).
     * Any other name is false.
     */
    private function isOrphaned(string $containerName, string $server): bool
    {
        if (! preg_match('/^task-(\d+)$/D', $containerName, $matches)) {
            return false;
        }

        $task = YakTask::query()->withoutGlobalScopes()->find((int) $matches[1]);

        if ($task === null || ($task->sandbox_host ?: SandboxReference::LOCAL) !== $server) {
            return true;
        }

        /** @var TaskStatus $status */
        $status = $task->status;

        return in_array($status, [
            TaskStatus::Success,
            TaskStatus::Failed,
            TaskStatus::Expired,
            TaskStatus::Cancelled,
        ], true);
    }

    /**
     * True when a deploy-* container has no branch_deployments row, or
     * its row has reached Destroyed.
     *
     * Active states (Pending/Starting/Running/Hibernated/Destroying/
     * Failed) are intentionally NOT swept here — they're either in use,
     * paused for hibernation, or about to be destroyed by the proper
     * DestroyDeploymentJob path. SweepExpiredDeploymentsJob handles
     * row-driven destruction; this method handles the inverse case
     * (containers without rows).
     */
    private function isDeploymentOrphan(string $containerName): bool
    {
        $deployment = BranchDeployment::withoutGlobalScopes()->where('container_name', $containerName)->first();

        if ($deployment === null) {
            return true;
        }

        return $deployment->status === DeploymentStatus::Destroyed;
    }

    /**
     * Resolve the source template/snapshot to clone from for a repository.
     *
     * Primary path: use the versioned ref stored by promoteToTemplate().
     * Legacy fallback: repos set up before Phase 5 (no versioned snapshot).
     */
    public function resolveSource(Repository $repository): string
    {
        // Primary: the canonical versioned ref stored by promoteToTemplate.
        if (! empty($repository->sandbox_snapshot)) {
            return $repository->sandbox_snapshot;
        }

        // Legacy fallback: repos set up before Phase 5 (before versioned snapshots).
        $templateName = $this->templateName($repository);
        $snapshotName = (string) config('yak.sandbox.snapshot_name', 'ready');

        if ($this->hasSnapshot($repository)) {
            return "{$templateName}/{$snapshotName}";
        }

        return $this->resolveBaseSource();
    }

    /**
     * The trusted base template: its snapshot when it has one, else the template itself.
     */
    public function resolveBaseSource(): string
    {
        $snapshotName = (string) config('yak.sandbox.snapshot_name', 'ready');
        $baseTemplate = (string) config('yak.sandbox.base_template', 'yak-base');
        $baseResult = Process::timeout(self::QUERY_TIMEOUT)->run("incus snapshot list {$baseTemplate} --format csv 2>/dev/null");

        if ($baseResult->exitCode() === 0 && in_array($snapshotName, self::snapshotNames($baseResult->output()), true)) {
            return "{$baseTemplate}/{$snapshotName}";
        }

        // Last resort: copy from the base template directly (no snapshot)
        return $baseTemplate;
    }

    private function configureResources(string $containerName): void
    {
        $cpu = (int) config('yak.sandbox.cpu_limit', 4);
        $memory = (string) config('yak.sandbox.memory_limit', '8GB');
        $disk = (string) config('yak.sandbox.disk_limit', '30GB');

        $this->exec("incus config set {$containerName} limits.cpu={$cpu} limits.memory={$memory}");
        Process::timeout(self::QUERY_TIMEOUT)->run("incus config device set {$containerName} root size={$disk} 2>/dev/null");
    }

    /**
     * The operator's extra variable names (Ansible `agent_extra_env`). The container
     * holds their values; the agent runner forwards exactly these names to Claude.
     *
     * @return list<string>
     */
    public static function passthroughNames(): array
    {
        return array_values(array_filter(array_map('trim', explode(',', (string) config('yak.agent_passthrough_env', '')))));
    }

    /**
     * Inject opted-in env vars into the Incus container via
     * `incus config set environment.*`. These values are passed to
     * every process started by `incus exec`, so `claude` and anything
     * it spawns (npm install, composer, pip, etc.) inherit them.
     *
     * The list of names comes from `yak.agent_passthrough_env`
     * (populated from Ansible vault's `agent_extra_env`). Values are
     * read from the Yak container's own env via getenv(). App
     * secrets (DB_PASSWORD, APP_KEY, etc.) are never forwarded —
     * only names explicitly listed get through.
     */
    private function configureEnvironment(string $containerName): void
    {
        $passthrough = (string) config('yak.agent_passthrough_env', '');
        if ($passthrough === '') {
            return;
        }

        foreach (array_filter(array_map('trim', explode(',', $passthrough))) as $name) {
            $value = getenv($name);
            if ($value === false) {
                continue;
            }

            $this->setVariable($containerName, $name, $value);
        }
    }

    /**
     * Not through exec(): the command holds the value, so no error of it may carry the command, the
     * output or the exception that has them.
     *
     * @throws SandboxNotCreated
     */
    private function setVariable(string $containerName, string $name, #[\SensitiveParameter] string $value): void
    {
        $isTimeout = false;

        try {
            $isSet = Process::timeout(self::EXEC_TIMEOUT)->run(sprintf(
                'incus config set %s %s=%s',
                escapeshellarg($containerName),
                escapeshellarg("environment.{$name}"),
                escapeshellarg($value),
            ))->successful();
        } catch (Throwable $exception) {
            $isSet = false;
            $isTimeout = $exception instanceof ProcessTimedOutException;
        }

        if (! $isSet) {
            $reason = $isTimeout ? 'reached its time limit' : 'failed';

            throw new SandboxNotCreated("Setting the variable {$name} on {$containerName} {$reason}.", isTimeout: $isTimeout);
        }
    }

    /**
     * Run a short readiness probe inside a booting container.
     *
     * Returns false rather than throwing when the probe times out or errors,
     * so the caller's polling loop gets another turn.
     *
     * @param  list<string>  $expectedOutput  when given, trimmed stdout must match one of these
     */
    private function probeSucceeds(string $command, array $expectedOutput = []): bool
    {
        try {
            $result = Process::timeout(self::PROBE_TIMEOUT)->run($command);
        } catch (Throwable) {
            return false;
        }

        if ($expectedOutput === []) {
            return $result->exitCode() === 0;
        }

        return in_array(trim($result->output()), $expectedOutput, true);
    }

    private function waitForReady(string $containerName, int $maxWaitSeconds = 60): void
    {
        $start = time();

        while (time() - $start < $maxWaitSeconds) {
            // A probe that hangs is just a not-ready-yet signal, so cap each
            // one well under $maxWaitSeconds and keep polling. Without the
            // cap these inherit the Process facade's 60s default, and a
            // single stuck probe outlives the whole wait window.
            if ($this->probeSucceeds("incus exec {$containerName} -- systemctl is-system-running 2>/dev/null", ['running', 'degraded'])
                && $this->probeSucceeds("incus exec {$containerName} -- docker info 2>/dev/null")) {
                return;
            }

            usleep(500_000); // 500ms
        }

        throw new RuntimeException("Sandbox {$containerName} did not become ready within {$maxWaitSeconds}s");
    }

    /**
     * Write a global git ignore file that excludes sandbox-only artifacts
     * from every commit inside the container.
     *
     * Git reads `~/.config/git/ignore` automatically (XDG), so this applies
     * to every repo without needing a `core.excludesFile` flag. Yak pulls
     * `.yak-artifacts/` out of the sandbox before commit and attaches the
     * files to the PR, so they must never end up in git.
     */
    private function installGlobalGitIgnore(string $containerName): void
    {
        $lines = [
            '# Managed by Yak - do not edit.',
            '# Yak collects these out-of-band and attaches them to the PR.',
            '.yak-artifacts/',
        ];

        $remotePath = '/home/yak/.config/git/ignore';
        $printfArgs = implode(' ', array_map(
            fn (string $line): string => escapeshellarg($line),
            $lines,
        ));

        $this->run(
            $containerName,
            sprintf(
                "mkdir -p %s && printf '%%s\n' %s > %s",
                escapeshellarg(dirname($remotePath)),
                $printfArgs,
                escapeshellarg($remotePath),
            ),
            timeout: 10,
        );
    }

    /**
     * Push the host's current yak-browser bundle into a sandbox, overwriting the
     * baked fallback, unless the sandbox already has the same file. On failure, log
     * a warning and continue: the baked version keeps walkthroughs working.
     */
    public function pushYakBrowser(string $containerName): void
    {
        $bundlePath = base_path('sandbox-tools/yak-browser/dist/yak-browser.js');

        if (! file_exists($bundlePath)) {
            Log::channel('yak')->warning('yak-browser bundle missing on host; sandbox will use baked fallback', [
                'expected' => $bundlePath,
                'container' => $containerName,
            ]);

            return;
        }

        try {
            $installed = $this->run($containerName, 'sha256sum /usr/local/bin/yak-browser 2>/dev/null', timeout: 10);

            if ($installed->successful() && str_starts_with(trim($installed->output()), (string) hash_file('sha256', $bundlePath))) {
                return;
            }

            $this->pushFile($containerName, $bundlePath, '/usr/local/bin/yak-browser');
            $this->run(
                $containerName,
                'chmod +x /usr/local/bin/yak-browser',
                timeout: 10,
                asRoot: true,
            );
        } catch (Throwable $e) {
            Log::channel('yak')->warning('yak-browser hot-update failed; sandbox will use baked fallback', [
                'container' => $containerName,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Put the app's enabled plugins into /opt/yak-plugins, root-owned and read-only so the agent cannot change plugin
     * code, unless the sandbox already holds the current bundle. Plugin files hold no secrets, so limited sandboxes get
     * them too. A failure is logged and never thrown.
     *
     * @return bool whether the sandbox holds the current bundle afterwards
     */
    public function pushPlugins(string $containerName): bool
    {
        $bundle = app(SandboxPluginBundle::class);

        try {
            $hash = $bundle->hash();

            if ($hash === null) {
                return false;
            }

            $installed = $this->run($containerName, 'cat ' . SandboxPluginBundle::SANDBOX_DIRECTORY . '/.hash 2>/dev/null', timeout: 10, asRoot: true);

            if ($installed->successful() && trim($installed->output()) === $hash) {
                return true;
            }

            $archive = $bundle->archivePath();
            $directory = SandboxPluginBundle::SANDBOX_DIRECTORY;
            // Research children share a sandbox and may push at once: each push stages under its own names, and the
            // swap never moves a folder into another; a push that loses the race keeps the winner's identical bundle.
            $suffix = uniqid();
            $temporary = "/tmp/yak-plugins-{$suffix}.tar.gz";
            $staging = "{$directory}.new-{$suffix}";
            $quotedHash = escapeshellarg($hash);

            $this->pushFile($containerName, (string) $archive, $temporary);

            $result = $this->run($containerName, implode(' && ', [
                "mkdir -p {$staging}",
                "tar -xzf {$temporary} -C {$staging}",
                "echo {$quotedHash} > {$staging}/.hash",
                "chown -R root:root {$staging}",
                "chmod -R u=rwX,go=rX {$staging}",
                "rm -f {$temporary}",
                "{ [ \"\$(cat {$directory}/.hash 2>/dev/null)\" = {$quotedHash} ] && rm -rf {$staging} || { rm -rf {$directory}; mv -T {$staging} {$directory} 2>/dev/null || rm -rf {$staging}; }; }",
                "[ \"\$(cat {$directory}/.hash)\" = {$quotedHash} ]",
            ]), timeout: 120, asRoot: true);

            if ($result->failed()) {
                throw new RuntimeException(mb_substr(trim($result->errorOutput()), 0, self::ERROR_MAX_LENGTH));
            }

            return true;
        } catch (Throwable $e) {
            Log::channel('yak')->warning('Pushing plugins into the sandbox failed; it starts without them', [
                'container' => $containerName,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * Push the host MCP config into the sandbox, without the servers that a connection replaces: {@see McpServerReader::reachingSandbox()}.
     */
    public function pushMcpConfig(string $containerName): void
    {
        $mcpConfigPath = config('yak.mcp_config_path');

        if ($mcpConfigPath === null || $mcpConfigPath === '' || ! file_exists($mcpConfigPath)) {
            return;
        }

        $config = json_decode((string) file_get_contents($mcpConfigPath), true);
        $servers = is_array($config) && is_array($config['mcpServers'] ?? null) ? $config['mcpServers'] : [];
        $kept = Arr::only($servers, app(McpServerReader::class)->reachingSandbox(array_map(strval(...), array_keys($servers))));

        if (count($kept) === count($servers)) {
            $this->pushMcpConfigFile($containerName, $mcpConfigPath);

            return;
        }

        $config['mcpServers'] = $kept === [] ? new \stdClass : $kept;
        $temporaryPath = (string) tempnam(sys_get_temp_dir(), 'yak-mcp-');

        try {
            file_put_contents($temporaryPath, json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            $this->pushMcpConfigFile($containerName, $temporaryPath);
        } finally {
            @unlink($temporaryPath);
        }
    }

    private function pushMcpConfigFile(string $containerName, string $path): void
    {
        Process::timeout(self::QUERY_TIMEOUT)->run(sprintf(
            'incus file push %s %s/home/yak/mcp-config.json',
            escapeshellarg($path),
            escapeshellarg($containerName),
        ));

        // `incus file push` lands files as root and keeps the source mode, which is
        // 0600 for a tempnam() file; the agent runs as yak and must read it.
        $this->run(
            $containerName,
            'chown yak:yak /home/yak/mcp-config.json && chmod 600 /home/yak/mcp-config.json',
            timeout: 10,
            asRoot: true,
        );
    }

    /**
     * Take everything out of a sandbox that the shared setup puts there: the operator's variables,
     * the MCP config and the registry login. A copy of a template or snapshot made before the repo
     * was public can carry them. Works on a stopped container, so every road runs it before the start
     * and nothing at boot can read what it removes. Only the two answers Incus gives for a variable that is not set ("not currently set") and a file that is not there ("file does not exist") count as removed; any other failure, such as a missing container, throws. Throws when a step
     * fails, so the sandbox does not go on to run with private access.
     *
     * @throws SandboxCommandFailed
     */
    public function removePrivateAccess(string $containerName): void
    {
        foreach (self::passthroughNames() as $name) {
            $result = Process::timeout(self::QUERY_TIMEOUT)->run(['incus', 'config', 'unset', $containerName, "environment.{$name}"]);

            if ($result->failed() && ! str_contains($result->errorOutput(), 'not currently set')) {
                throw SandboxCommandFailed::for('removing the shared credentials of a public repo', $result);
            }
        }

        foreach (['/home/yak/mcp-config.json', '/home/yak/.docker/config.json'] as $path) {
            $result = Process::timeout(self::QUERY_TIMEOUT)->run(['incus', 'file', 'delete', $containerName . $path]);

            if ($result->failed() && ! str_contains($result->errorOutput(), 'file does not exist')) {
                throw SandboxCommandFailed::for('removing the shared credentials of a public repo', $result);
            }
        }
    }

    /**
     * Push the host's Docker client config (~/.docker/config.json) into the
     * sandbox so `docker pull` can fetch from private registries without
     * rebuilding images locally. The file holds base64-encoded auth tokens
     * per registry; ansible renders it from vault credentials.
     *
     * Silently skips when the host file doesn't exist — repos that only need
     * public images keep working unchanged.
     */
    private function pushDockerConfig(string $containerName): void
    {
        $dockerConfigSource = (string) config('yak.sandbox.docker_config_source', '/home/yak/.docker/config.json');

        if (! file_exists($dockerConfigSource)) {
            return;
        }

        $this->run(
            $containerName,
            'mkdir -p /home/yak/.docker',
            timeout: 10,
            asRoot: true,
        );

        Process::timeout(self::QUERY_TIMEOUT)->run(sprintf(
            'incus file push %s %s/home/yak/.docker/config.json',
            escapeshellarg($dockerConfigSource),
            escapeshellarg($containerName),
        ));

        // `incus file push` lands files as root; chown + tighten perms so
        // the embedded auth tokens aren't world-readable inside the sandbox.
        $this->run(
            $containerName,
            'chown -R yak:yak /home/yak/.docker && chmod 600 /home/yak/.docker/config.json',
            timeout: 10,
            asRoot: true,
        );
    }

    /**
     * Stop a container that is about to be snapshotted, copied, or destroyed.
     *
     * `incus stop` defaults to `--timeout -1`, i.e. wait forever for a clean
     * shutdown. A sandbox that just finished a setup run is usually holding a
     * dev server, a docker daemon, or a stray agent process that never exits,
     * so the graceful path can outlast any wrapper timeout we set. Give it a
     * bounded window and then kill it: the container's only remaining job is
     * to be captured or deleted, so a hard stop costs nothing.
     */
    private function stopBeforeCapture(string $containerName): void
    {
        $graceful = Process::timeout(self::STOP_TIMEOUT + 30)
            ->run("incus stop {$containerName} --timeout " . self::STOP_TIMEOUT);

        if ($graceful->exitCode() === 0) {
            return;
        }

        Log::channel('yak')->warning('Graceful sandbox stop failed, forcing', [
            'container' => $containerName,
            'error' => trim($graceful->errorOutput()),
        ]);

        $this->exec("incus stop {$containerName} --force", timeout: self::STOP_TIMEOUT);
    }

    private function exec(string $command, ?int $timeout = null): void
    {
        $result = Process::timeout($timeout ?? self::EXEC_TIMEOUT)->run($command);

        if ($result->exitCode() !== 0) {
            $error = mb_substr($result->errorOutput(), 0, self::ERROR_MAX_LENGTH);

            throw new RuntimeException("Incus command failed: {$command}\n{$error}");
        }
    }

    /**
     * Build the `incus exec` shell command, wrapping the payload in
     * `sudo -u yak` unless the caller explicitly needs root.
     *
     * @param  array<string, string>  $env
     */
    private function buildExecCommand(string $containerName, string $command, bool $asRoot, array $env = []): string
    {
        if ($asRoot) {
            // `incus exec` runs as root by default and preserves the
            // container's environment, so no further wrapping needed.
            $shell = 'bash -c ' . escapeshellarg($command);
        } else {
            // sudo's default env_reset scrubs everything except a
            // small allowlist, which would eat the agent passthrough
            // vars we just set on the container. --preserve-env=<list>
            // whitelists exactly the ones we forwarded.
            $preserve = $this->preserveEnvFlag(array_keys($env));
            $shell = 'sudo -u yak' . $preserve . ' -H bash -c ' . escapeshellarg($command);
        }

        $envFlags = '';

        foreach ($env as $name => $value) {
            $envFlags .= ' --env ' . escapeshellarg("{$name}={$value}");
        }

        return sprintf(
            'incus exec %s%s -- %s',
            escapeshellarg($containerName),
            $envFlags,
            $shell,
        );
    }

    /**
     * Argv form of the same command, for proc_open without a shell.
     *
     * @return list<string>
     */
    private function buildExecArgv(string $containerName, string $command, bool $asRoot): array
    {
        $tail = $asRoot
            ? ['bash', '-c', $command]
            : array_merge(
                ['sudo', '-u', 'yak'],
                $this->preserveEnvArgs(),
                ['-H', 'bash', '-c', $command],
            );

        return array_merge(['incus', 'exec', $containerName, '--'], $tail);
    }

    /**
     * Build the `--preserve-env=NAME1,NAME2` flag for sudo, based on
     * `yak.agent_passthrough_env`. Returns an empty string when
     * nothing is configured so the sudo invocation stays clean.
     *
     * @param  list<string|int>  $extraNames
     */
    private function preserveEnvFlag(array $extraNames = []): string
    {
        $passthrough = (string) config('yak.agent_passthrough_env', '');
        $names = array_merge(array_filter(array_map('trim', explode(',', $passthrough))), array_map('strval', $extraNames));

        if ($names === []) {
            return '';
        }

        return ' --preserve-env=' . escapeshellarg(implode(',', $names));
    }

    /**
     * Argv form of preserveEnvFlag — returns 0 or 1 element.
     *
     * @return list<string>
     */
    private function preserveEnvArgs(): array
    {
        $passthrough = (string) config('yak.agent_passthrough_env', '');
        if ($passthrough === '') {
            return [];
        }

        $names = array_filter(array_map('trim', explode(',', $passthrough)));
        if ($names === []) {
            return [];
        }

        return ['--preserve-env=' . implode(',', $names)];
    }
}
