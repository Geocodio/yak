<?php

namespace App\Services\Threads\Files;

use App\DataTransferObjects\Files\FileContent;
use App\DataTransferObjects\Files\FileEntry;
use App\DataTransferObjects\Files\FolderListing;
use App\Enums\FileScope;
use App\Exceptions\SandboxCommandFailed;
use App\Models\Thread;
use App\Services\Threads\Contracts\SandboxManager;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Reads folders and files in a thread's sandbox through fixed shell snippets.
 * Every path reaches the shell through escapeshellarg.
 */
class SandboxFiles
{
    public const COMMAND_TIMEOUT_SECONDS = 20;

    public const SEARCH_LIMIT = 100;

    private const EXIT_OUTSIDE_ROOT = 3;

    private const EXIT_NOT_A_FILE = 4;

    private const EXIT_LOCKED = 5;

    private const BINARY_PROBE_BYTES = 8192;

    /** @var array<string, string> */
    private const LANGUAGES = [
        'js' => 'javascript', 'mjs' => 'javascript', 'cjs' => 'javascript', 'jsx' => 'javascript',
        'ts' => 'typescript', 'mts' => 'typescript', 'cts' => 'typescript', 'tsx' => 'typescript',
        'json' => 'json', 'jsonc' => 'json', 'php' => 'php', 'py' => 'python', 'rb' => 'ruby', 'go' => 'go',
        'rs' => 'rust', 'java' => 'java', 'kt' => 'kotlin', 'cs' => 'csharp', 'c' => 'c', 'h' => 'c',
        'cpp' => 'cpp', 'cc' => 'cpp', 'hpp' => 'cpp', 'swift' => 'swift', 'css' => 'css', 'scss' => 'scss',
        'less' => 'less', 'html' => 'html', 'htm' => 'html', 'vue' => 'html', 'svelte' => 'html',
        'xml' => 'xml', 'svg' => 'xml', 'sql' => 'sql', 'yml' => 'yaml', 'yaml' => 'yaml', 'toml' => 'toml',
        'ini' => 'config', 'env' => 'config', 'conf' => 'config', 'sh' => 'shell', 'bash' => 'shell',
        'zsh' => 'shell', 'diff' => 'diff', 'patch' => 'diff', 'md' => 'markdown', 'lua' => 'lua',
    ];

    /**
     * One level of a folder: directories first, then files, each by name without regard to case.
     *
     * @return list<FileEntry>
     */
    public function tree(Thread $thread, FileScope $scope, string $directory): array
    {
        return $this->listFolder($thread, $scope, $directory)->entries;
    }

    /**
     * One level of a folder, cut at the tree limit. A missing folder, or a path that is a file, is not found.
     */
    public function listFolder(Thread $thread, FileScope $scope, string $directory, ?string $repo = null): FolderListing
    {
        $absolute = SandboxPath::resolveDirectory($thread, $scope, $directory, $repo);
        $guard = $this->guard($thread, $scope, $absolute, $repo);

        $result = $this->exec($thread, sprintf(
            "%s[ -d %s ] || exit %d; find %s -mindepth 1 -maxdepth 1 -printf '%%y\\t%%s\\t%%f\\0'",
            $guard,
            escapeshellarg($absolute),
            self::EXIT_NOT_A_FILE,
            escapeshellarg($absolute),
        ));

        $this->failOnGuard($result->exitCode());

        $entries = [];

        foreach (explode("\0", $result->output()) as $record) {
            $parts = explode("\t", $record, 3);

            if (count($parts) !== 3) {
                continue;
            }

            [$type, $size, $name] = $parts;
            $child = rtrim($absolute, '/') . '/' . $name;
            $isDirectory = $type === 'd';

            $entries[] = new FileEntry(
                $name,
                SandboxPath::display($thread, $scope, $child, $repo),
                $isDirectory,
                SandboxPath::isWritable($child),
                $isDirectory ? null : (int) $size,
            );
        }

        usort($entries, fn (FileEntry $left, FileEntry $right): int => [! $left->isDirectory, mb_strtolower($left->name)]
            <=> [! $right->isDirectory, mb_strtolower($right->name)]);

        $limit = (int) config('yak.files.tree_limit');

        return new FolderListing(array_slice($entries, 0, $limit), count($entries) > $limit);
    }

    /**
     * Tracked and untracked, not ignored repository files whose path contains the query, case-insensitively.
     * Git must exit 0 (or 141 when a later stage closes the pipe), grep 0, 1 (no match) or 141; any other status exits 2.
     *
     * @return array{matches: list<array{name: string, path: string}>, truncated: bool}
     */
    public function search(Thread $thread, string $query): array
    {
        $root = SandboxPath::root($thread, FileScope::Repository);

        $result = $this->exec($thread, sprintf(
            '%s git -C %s ls-files -z --cached --others --exclude-standard | grep -z -i -F -e %s | head -z -n %d; codes=("${PIPESTATUS[@]}"); case ${codes[0]} in 0|141) ;; *) exit 2;; esac; case ${codes[1]} in 0|1|141) ;; *) exit 2;; esac',
            $this->guard($thread, FileScope::Repository, $root),
            escapeshellarg($root),
            escapeshellarg($query),
            self::SEARCH_LIMIT + 1,
        ));

        $this->failOnGuard($result->exitCode());

        if ($result->exitCode() !== 0) {
            throw new SandboxCommandFailed('A sandbox file command failed.');
        }

        $paths = array_values(array_filter(explode("\0", rtrim($result->output(), "\n")), fn (string $path): bool => $path !== ''));
        $matches = array_map(fn (string $path): array => ['name' => basename($path), 'path' => $path], array_slice($paths, 0, self::SEARCH_LIMIT));

        return ['matches' => $matches, 'truncated' => count($paths) > self::SEARCH_LIMIT];
    }

    public function read(Thread $thread, FileScope $scope, string $path, ?string $repo = null): FileContent
    {
        $absolute = SandboxPath::resolve($thread, $scope, $path, $repo);
        $isRepository = $scope === FileScope::Repository;
        $root = SandboxPath::root($thread, $scope, $repo);

        return $this->fetch(
            $thread,
            $absolute,
            SandboxPath::display($thread, $scope, $absolute, $repo),
            $this->guard($thread, $scope, $absolute, $repo),
            $isRepository ? [$root, SandboxPath::display($thread, $scope, $absolute, $repo)] : null,
            $this->openedGuard($thread, $scope, $repo),
        );
    }

    /**
     * The bytes of an image file, or only its size when it is over the preview cap. A null `$baseSha` reads the working
     * copy; a commit reads the file as that commit holds it, which needs no file on disk.
     *
     * @return array{size: int, bytes: ?string}
     */
    public function readImage(Thread $thread, FileScope $scope, string $path, ?string $repo = null, ?string $baseSha = null): array
    {
        $absolute = SandboxPath::resolve($thread, $scope, $path, $repo);
        $max = (int) config('yak.files.max_image_bytes');

        if ($baseSha === null) {
            $file = escapeshellarg($absolute);
            $script = sprintf(
                '%s [ -f %s ] || exit %d; size=$(stat -L -c %%s -- %s); echo "$size"; if [ "$size" -le %d ]; then base64 -w0 -- %s; fi; echo',
                $this->guard($thread, $scope, $absolute, $repo),
                $file,
                self::EXIT_NOT_A_FILE,
                $file,
                $max,
                $file,
            );
        } else {
            $object = escapeshellarg($baseSha . ':' . SandboxPath::display($thread, $scope, $absolute, $repo));
            $root = escapeshellarg(SandboxPath::root($thread, $scope, $repo));
            $script = sprintf(
                'size=$(git -C %1$s cat-file -s %2$s 2>/dev/null) || exit %3$d; echo "$size"; if [ "$size" -le %4$d ]; then git -C %1$s show %2$s | base64 -w0; fi; echo',
                $root,
                $object,
                self::EXIT_NOT_A_FILE,
                $max,
            );
        }

        $result = $this->exec($thread, $script);
        $this->failOnGuard($result->exitCode());

        [$sizeLine, $bodyLine] = [...explode("\n", $result->output()), '', ''];
        $size = (int) trim($sizeLine);

        return ['size' => $size, 'bytes' => $size > $max ? null : (string) base64_decode(trim($bodyLine), true)];
    }

    public function readRaw(Thread $thread, string $absolutePath): FileContent
    {
        return $this->fetch($thread, $absolutePath, $absolutePath, '', null, $this->openedGuard(null, null, null));
    }

    /**
     * @param  array{0: string, 1: string}|null  $git  repository root and the path relative to it
     */
    private function fetch(Thread $thread, string $absolute, string $displayPath, string $guard, ?array $git, string $openedGuard): FileContent
    {
        $maxBytes = (int) config('yak.files.max_edit_bytes');
        $path = escapeshellarg($absolute);

        $headScript = $git === null ? 'echo -' : sprintf(
            'if git -C %1$s cat-file -e %2$s 2>/dev/null; then git -C %1$s show %2$s | head -c %3$d | base64 -w0; echo; else echo -; fi',
            escapeshellarg($git[0]),
            escapeshellarg('HEAD:' . $git[1]),
            $maxBytes + 1,
        );

        // The file is opened once and the opened file is checked, so a link swapped after the guard cannot lead the read elsewhere.
        $result = $this->exec($thread, sprintf(
            '%s [ -f %s ] || exit %d; exec 3< %s || exit %d; real=$(readlink /proc/$$/fd/3); %s [ -f /proc/$$/fd/3 ] || exit %d; stat -L -c %%s -- /proc/$$/fd/3; head -c %d <&3 | base64 -w0; echo; %s',
            $guard,
            $path,
            self::EXIT_NOT_A_FILE,
            $path,
            self::EXIT_NOT_A_FILE,
            $openedGuard,
            self::EXIT_NOT_A_FILE,
            $maxBytes + 1,
            $headScript,
        ));

        $this->failOnGuard($result->exitCode());

        [$sizeLine, $bodyLine, $headLine] = [...explode("\n", $result->output()), '', '', ''];

        $bytes = (string) base64_decode(trim($bodyLine), true);
        $size = (int) trim($sizeLine);
        $isTooLarge = $size > $maxBytes;
        $isBinary = ! $isTooLarge && $this->isBinary($bytes);
        $isText = ! $isTooLarge && ! $isBinary;

        return new FileContent(
            $displayPath,
            hash('sha256', $bytes),
            $size,
            $isBinary,
            $isTooLarge,
            $isText ? $bytes : null,
            $isText ? $this->decodeHead(trim($headLine)) : null,
            $this->language($absolute),
        );
    }

    /** Runs one snippet in the sandbox and gives up after the file command bound, without naming the path. */
    private function exec(Thread $thread, string $script): ProcessResult
    {
        try {
            return app(SandboxManager::class)->exec($thread, ['bash', '-lc', $script], null, [], self::COMMAND_TIMEOUT_SECONDS);
        } catch (ProcessTimedOutException) {
            throw new SandboxCommandFailed('A sandbox file command timed out.');
        }
    }

    private function decodeHead(string $line): ?string
    {
        if ($line === '-') {
            return null;
        }

        $decoded = base64_decode($line, true);

        return $decoded === false || $this->isBinary($decoded) ? null : $decoded;
    }

    private function isBinary(string $bytes): bool
    {
        return str_contains(substr($bytes, 0, self::BINARY_PROBE_BYTES), "\0") || ! mb_check_encoding($bytes, 'UTF-8');
    }

    private function language(string $absolute): string
    {
        return self::LANGUAGES[strtolower(pathinfo($absolute, PATHINFO_EXTENSION))] ?? 'text';
    }

    /** Shell prefix that exits 5 when the real path, after symlinks, lies in a locked folder. */
    private function lockGuard(string $absolute): string
    {
        $arms = implode('|', array_map(fn (string $folder): string => escapeshellarg($folder) . '|' . escapeshellarg($folder) . '/*', array_keys(SandboxPath::LOCKED)));

        return sprintf('locked=$(realpath -m -- %s) || exit %d; case "$locked" in %s) exit %d;; esac;', escapeshellarg($absolute), self::EXIT_NOT_A_FILE, $arms, self::EXIT_LOCKED);
    }

    /** Shell prefix that exits 3 when a symlink leads out of the repository root, and 5 for a locked folder. */
    private function guard(Thread $thread, FileScope $scope, string $absolute, ?string $repo = null): string
    {
        $lock = $this->lockGuard($absolute);

        if ($scope === FileScope::Sandbox) {
            return $lock;
        }

        $root = escapeshellarg(SandboxPath::root($thread, $scope, $repo));

        return $lock . sprintf(
            'real=$(realpath -e -- %1$s) || exit %4$d; top=$(realpath -e -- %2$s) || exit %4$d; case "$real" in "$top"|"$top"/*) ;; *) exit %3$d;; esac;',
            escapeshellarg($absolute),
            $root,
            self::EXIT_OUTSIDE_ROOT,
            self::EXIT_NOT_A_FILE,
        );
    }

    /** Shell test on the real path of the file that was opened as descriptor 3: not in a locked folder, and in the root for a repository. */
    private function openedGuard(?Thread $thread, ?FileScope $scope, ?string $repo): string
    {
        $arms = implode('|', array_map(fn (string $folder): string => escapeshellarg($folder) . '|' . escapeshellarg($folder) . '/*', array_keys(SandboxPath::LOCKED)));
        $guard = sprintf('case "$real" in %s) exit %d;; esac;', $arms, self::EXIT_LOCKED);

        if ($thread === null || $scope !== FileScope::Repository) {
            return $guard;
        }

        return $guard . sprintf('top=$(realpath -e -- %s) || exit %d; case "$real" in "$top"|"$top"/*) ;; *) exit %d;; esac;', escapeshellarg(SandboxPath::root($thread, $scope, $repo)), self::EXIT_NOT_A_FILE, self::EXIT_OUTSIDE_ROOT);
    }

    private function failOnGuard(?int $exitCode): void
    {
        match ($exitCode) {
            self::EXIT_LOCKED => throw new LockedFilePath('Yak keeps sign-ins and process details out of reach.'),
            self::EXIT_OUTSIDE_ROOT => throw new InvalidFilePath('The path is outside the allowed folder.'),
            self::EXIT_NOT_A_FILE => throw new NotFoundHttpException('Not a file.'),
            default => null,
        };
    }
}
