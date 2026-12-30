<?php

use App\Enums\FileScope;
use App\Exceptions\SandboxCommandFailed;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\FakeSandboxManager;
use App\Services\Threads\Files\InvalidFilePath;
use App\Services\Threads\Files\LockedFilePath;
use App\Services\Threads\Files\SandboxFiles;
use App\Services\Threads\Files\SandboxPath;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Facades\Process;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Process\Exception\ProcessTimedOutException as SymfonyTimedOut;
use Symfony\Component\Process\Process as SymfonyProcess;
use Tests\Support\DiskSandboxManager;

beforeEach(function () {
    $this->thread = DiskSandboxManager::boot();
    $this->disk = app(SandboxManager::class);
    $this->files = app(SandboxFiles::class);
});

afterEach(fn () => $this->disk->delete());

it('lists one level, directories first, by name without regard to case', function () {
    $this->disk->write('workspace/README.md', 'four');
    $this->disk->write('workspace/app.ts', '12345');
    $this->disk->write('workspace/src/deeper.ts', '');
    mkdir("{$this->disk->workspace}/Zeta");

    $listing = $this->files->listFolder($this->thread, FileScope::Repository, '');

    expect(array_map(fn ($entry) => $entry->toArray(), $listing->entries))->toBe([
        ['name' => 'src', 'path' => 'src', 'isDirectory' => true, 'isWritable' => true, 'size' => null],
        ['name' => 'Zeta', 'path' => 'Zeta', 'isDirectory' => true, 'isWritable' => true, 'size' => null],
        ['name' => 'app.ts', 'path' => 'app.ts', 'isDirectory' => false, 'isWritable' => true, 'size' => 5],
        ['name' => 'README.md', 'path' => 'README.md', 'isDirectory' => false, 'isWritable' => true, 'size' => 4],
    ])->and($listing->truncated)->toBeFalse()
        ->and($this->files->tree($this->thread, FileScope::Repository, 'src')[0]->path)->toBe('src/deeper.ts')
        ->and($this->files->listFolder($this->thread, FileScope::Repository, 'Zeta')->entries)->toBe([])
        ->and($this->disk->calls[0]['arguments']['timeout'])->toBe(20)
        ->and($this->disk->calls[0]['arguments']['command'][1])->toBe('-lc');

    config(['yak.files.tree_limit' => 4]);
    expect($this->files->listFolder($this->thread, FileScope::Repository, '')->truncated)->toBeFalse();

    config(['yak.files.tree_limit' => 3]);
    $cut = $this->files->listFolder($this->thread, FileScope::Repository, '');
    expect($cut->entries)->toHaveCount(3)->and($cut->truncated)->toBeTrue();
});

it('lists the whole sandbox from the root and marks system folders read only', function () {
    $entries = collect($this->files->listFolder($this->thread, FileScope::Sandbox, '')->entries)->keyBy('name');

    expect($entries['etc']->path)->toBe('/etc')
        ->and($entries['etc']->isWritable)->toBeFalse();
});

it('passes hostile names to the shell as plain text', function () {
    $name = "a b' \$(touch hacked) \"c\".txt";
    $this->disk->write("workspace/{$name}", 'safe');
    $folder = 'd $(touch hacked) e';
    $this->disk->write("workspace/{$folder}/inside.txt", 'x');

    expect($this->files->read($this->thread, FileScope::Repository, $name)->content)->toBe('safe')
        ->and($this->files->listFolder($this->thread, FileScope::Repository, '')->entries[1]->name)->toBe($name)
        ->and($this->files->listFolder($this->thread, FileScope::Repository, $folder)->entries[0]->name)->toBe('inside.txt')
        ->and(file_exists("{$this->disk->root}/hacked"))->toBeFalse()
        ->and(file_exists("{$this->disk->workspace}/hacked"))->toBeFalse();
});

it('reads a file with its hash, size and committed version', function () {
    $this->disk->write('workspace/src/a.ts', "const a = 0;\n");
    $this->disk->commit();
    $this->disk->write('workspace/src/a.ts', "const a = 1;\n");
    $this->disk->write('workspace/new.txt', 'x');

    $changed = $this->files->read($this->thread, FileScope::Repository, 'src/a.ts');

    expect($changed->toArray())->toBe([
        'path' => 'src/a.ts',
        'sha256' => hash('sha256', "const a = 1;\n"),
        'size' => 13,
        'isBinary' => false,
        'isTooLarge' => false,
        'content' => "const a = 1;\n",
        'headContent' => "const a = 0;\n",
        'language' => 'typescript',
    ])->and($this->files->read($this->thread, FileScope::Repository, 'new.txt')->headContent)->toBeNull();

    $raw = $this->files->readRaw($this->thread, "{$this->disk->workspace}/src/a.ts");
    expect($raw->path)->toBe("{$this->disk->workspace}/src/a.ts")
        ->and($raw->content)->toBe("const a = 1;\n")
        ->and($raw->headContent)->toBeNull();
});

it('never returns an oversized or a binary file as text', function () {
    config(['yak.files.max_edit_bytes' => 9000]);
    $this->disk->write('workspace/full.txt', str_repeat('a', 9000));
    $this->disk->write('workspace/over.txt', str_repeat('a', 9001));
    $this->disk->write('workspace/early.bin', str_repeat('a', 8191) . "\0");
    $this->disk->write('workspace/late.txt', str_repeat('a', 8192) . "\0");
    $this->disk->write('workspace/latin.dat', "\xff\xfe\xfa");
    $this->disk->commit();

    $read = fn (string $path) => $this->files->read($this->thread, FileScope::Repository, $path);

    expect($read('full.txt')->isTooLarge)->toBeFalse()
        ->and(strlen((string) $read('full.txt')->content))->toBe(9000)
        ->and($read('over.txt')->isTooLarge)->toBeTrue()
        ->and($read('over.txt')->isBinary)->toBeFalse()
        ->and($read('over.txt')->content)->toBeNull()
        ->and($read('over.txt')->headContent)->toBeNull()
        ->and($read('over.txt')->size)->toBe(9001)
        ->and($read('early.bin')->isBinary)->toBeTrue()
        ->and($read('early.bin')->content)->toBeNull()
        ->and($read('early.bin')->headContent)->toBeNull()
        ->and($read('late.txt')->isBinary)->toBeFalse()
        ->and($read('latin.dat')->isBinary)->toBeTrue();

    $this->disk->write('workspace/early.bin', 'now text');
    expect($read('early.bin')->content)->toBe('now text')
        ->and($read('early.bin')->headContent)->toBeNull();
});

it('names the language from the extension', function () {
    $languages = [
        'js' => 'javascript', 'mjs' => 'javascript', 'cjs' => 'javascript', 'jsx' => 'javascript',
        'ts' => 'typescript', 'mts' => 'typescript', 'cts' => 'typescript', 'tsx' => 'typescript',
        'json' => 'json', 'jsonc' => 'json', 'php' => 'php', 'py' => 'python', 'rb' => 'ruby', 'go' => 'go',
        'rs' => 'rust', 'java' => 'java', 'kt' => 'kotlin', 'cs' => 'csharp', 'c' => 'c', 'h' => 'c',
        'cpp' => 'cpp', 'cc' => 'cpp', 'hpp' => 'cpp', 'swift' => 'swift', 'css' => 'css', 'scss' => 'scss',
        'less' => 'less', 'html' => 'html', 'htm' => 'html', 'vue' => 'html', 'svelte' => 'html',
        'xml' => 'xml', 'svg' => 'xml', 'sql' => 'sql', 'yml' => 'yaml', 'yaml' => 'yaml', 'toml' => 'toml',
        'ini' => 'config', 'env' => 'config', 'conf' => 'config', 'sh' => 'shell', 'bash' => 'shell',
        'zsh' => 'shell', 'diff' => 'diff', 'patch' => 'diff', 'md' => 'markdown', 'lua' => 'lua',
        'PHP' => 'php', 'unknown' => 'text',
    ];
    $sandbox = new FakeSandboxManager;
    app()->instance(SandboxManager::class, $sandbox);
    $found = [];

    foreach (array_keys($languages) as $extension) {
        $sandbox->queueExecResult(Process::result("0\n\n-\n"));
        $found[$extension] = $this->files->read($this->thread, FileScope::Repository, "a.{$extension}")->language;
    }

    expect($found)->toBe($languages);
});

it('answers not found for what is not there or not the right kind', function (Closure $request) {
    $this->disk->write('workspace/README.md', 'x');
    mkdir("{$this->disk->workspace}/docs");

    expect(fn () => $request->call($this))->toThrow(NotFoundHttpException::class);
})->with([
    'a missing folder' => [fn () => $this->files->listFolder($this->thread, FileScope::Repository, 'nowhere')],
    'a missing folder in the sandbox' => [fn () => $this->files->listFolder($this->thread, FileScope::Sandbox, '/nowhere-at-all')],
    'a file as a folder' => [fn () => $this->files->listFolder($this->thread, FileScope::Repository, 'README.md')],
    'a folder as a file' => [fn () => $this->files->read($this->thread, FileScope::Repository, 'docs')],
    'a missing file' => [fn () => $this->files->read($this->thread, FileScope::Repository, 'gone.txt')],
    'a missing image' => [fn () => $this->files->readImage($this->thread, FileScope::Repository, 'gone.png')],
]);

it('refuses links that lead out of the repository', function () {
    $this->disk->write('outside/secret.txt', 'secret');
    symlink("{$this->disk->root}/outside", "{$this->disk->workspace}/folder");
    symlink("{$this->disk->root}/outside/secret.txt", "{$this->disk->workspace}/file.png");

    expect(fn () => $this->files->listFolder($this->thread, FileScope::Repository, 'folder'))->toThrow(InvalidFilePath::class, 'The path is outside the allowed folder.')
        ->and(fn () => $this->files->read($this->thread, FileScope::Repository, 'file.png'))->toThrow(InvalidFilePath::class, 'The path is outside the allowed folder.')
        ->and(fn () => $this->files->readImage($this->thread, FileScope::Repository, 'file.png'))->toThrow(InvalidFilePath::class)
        ->and($this->files->read($this->thread, FileScope::Sandbox, "{$this->disk->workspace}/file.png")->content)->toBe('secret');
});

it('refuses links into the sign-in folder and /proc, wherever the person asks from', function () {
    $token = $this->disk->write('home/.config/yak/gh-token', 'gho_secret');
    symlink($token, "{$this->disk->workspace}/token");
    symlink(dirname($token), "{$this->disk->workspace}/signins");
    symlink('/proc/version', "{$this->disk->workspace}/kernel");

    foreach (['token', 'kernel'] as $link) {
        foreach ([FileScope::Repository, FileScope::Sandbox] as $scope) {
            expect(fn () => $this->files->read($this->thread, $scope, "{$this->disk->workspace}/{$link}"))->toThrow(LockedFilePath::class);
        }
    }

    expect(fn () => $this->files->listFolder($this->thread, FileScope::Sandbox, "{$this->disk->workspace}/signins"))->toThrow(LockedFilePath::class)
        ->and(fn () => $this->files->readImage($this->thread, FileScope::Sandbox, "{$this->disk->workspace}/token"))->toThrow(LockedFilePath::class)
        // The reader without a path check of its own still checks the file it opened.
        ->and(fn () => $this->files->readRaw($this->thread, "{$this->disk->workspace}/token"))->toThrow(LockedFilePath::class)
        ->and(fn () => $this->files->readRaw($this->thread, "{$this->disk->workspace}/kernel"))->toThrow(LockedFilePath::class)
        ->and($this->files->listFolder($this->thread, FileScope::Sandbox, "{$this->disk->home}/.config")->entries)->toHaveCount(1);

    ThreadRepository::factory()->create(['thread_id' => $this->thread->id, 'repo' => 'acme/signins', 'role' => 'changes', 'sandbox_path' => "{$this->disk->workspace}/signins"]);
    $this->thread->repositories()->where('repo', 'acme/widgets')->update(['sandbox_path' => "{$this->disk->workspace}/signins"]);
    expect(fn () => $this->files->search($this->thread, 'gh'))->toThrow(LockedFilePath::class);

    // The guard before the open can be raced, so the opened descriptor is checked again.
    $opened = explode('exec 3< ', $this->disk->calls[0]['arguments']['command'][2])[1];
    expect($opened)->toContain('case "$real" in "$top"|"$top"/*)');
    expect($this->disk->calls[0]['arguments']['command'][2])->toContain('exec 3< ')
        ->toContain('real=$(readlink /proc/$$/fd/3)')
        ->toContain('case "$real" in "$top"|"$top"/*)')
        ->toContain('<&3');
});

it('refuses locked and unsafe paths before anything runs', function (FileScope $scope, string $path, string $exception) {
    expect(fn () => $this->files->read($this->thread, $scope, $path))->toThrow($exception)
        ->and($this->disk->calls)->toBe([]);
})->with([
    'the sign-in folder' => [FileScope::Sandbox, '/home/yak/.config/yak', LockedFilePath::class],
    'under the sign-in folder' => [FileScope::Sandbox, '/home/yak/.config/yak/sub/gh-token', LockedFilePath::class],
    'proc' => [FileScope::Sandbox, '/proc', LockedFilePath::class],
    'proc environment' => [FileScope::Sandbox, '//proc/./self/environ', LockedFilePath::class],
    'a parent segment' => [FileScope::Repository, '../etc/passwd', InvalidFilePath::class],
    'a parent segment inside' => [FileScope::Repository, 'a/../../b', InvalidFilePath::class],
    'a parent segment in the sandbox' => [FileScope::Sandbox, '/home/yak/../root/x', InvalidFilePath::class],
    'an absolute path outside' => [FileScope::Repository, '/etc/passwd', InvalidFilePath::class],
    'a NUL byte' => [FileScope::Repository, "a\0b", InvalidFilePath::class],
    'no path' => [FileScope::Repository, '', InvalidFilePath::class],
]);

it('resolves paths under the root of the named repository', function () {
    $workspace = $this->disk->workspace;
    ThreadRepository::factory()->create(['thread_id' => $this->thread->id, 'repo' => 'acme/site', 'role' => 'changes', 'sandbox_path' => "{$workspace}/site/"]);

    expect(SandboxPath::resolve($this->thread, FileScope::Repository, 'src/./Order Page.tsx'))->toBe("{$workspace}/src/Order Page.tsx")
        ->and(SandboxPath::resolve($this->thread, FileScope::Repository, "{$workspace}/a.ts"))->toBe("{$workspace}/a.ts")
        ->and(SandboxPath::resolve($this->thread, FileScope::Repository, $workspace))->toBe($workspace)
        ->and(SandboxPath::root($this->thread, FileScope::Repository, 'acme/site'))->toBe("{$workspace}/site")
        ->and(SandboxPath::resolve($this->thread, FileScope::Sandbox, '/etc/hosts'))->toBe('/etc/hosts')
        ->and(SandboxPath::resolve($this->thread, FileScope::Sandbox, 'etc/hosts'))->toBe('/etc/hosts')
        ->and(SandboxPath::resolve($this->thread, FileScope::Repository, 'a.ts', 'acme/site'))->toBe("{$workspace}/site/a.ts")
        ->and(SandboxPath::resolve($this->thread, FileScope::Repository, 'a.ts', 'acme/unknown'))->toBe("{$workspace}/a.ts")
        ->and(SandboxPath::resolveDirectory($this->thread, FileScope::Repository, ''))->toBe($workspace)
        ->and(SandboxPath::display($this->thread, FileScope::Repository, "{$workspace}/site/app/a.php", 'acme/site'))->toBe('app/a.php')
        ->and(SandboxPath::display($this->thread, FileScope::Sandbox, '/etc/hosts'))->toBe('/etc/hosts')
        ->and(fn () => SandboxPath::resolve($this->thread, FileScope::Repository, "{$workspace}-other/a.ts"))->toThrow(InvalidFilePath::class);

    // A thread without a checkout row has the workspace as its root.
    expect(SandboxPath::root(Thread::factory()->create(), FileScope::Repository))->toBe($workspace);

    $this->disk->write('workspace/site/index.html', 'x');
    expect($this->files->listFolder($this->thread, FileScope::Repository, '', 'acme/site')->entries[0]->path)->toBe('index.html');
});

it('knows where the editor may write', function (string $path, bool $isWritable) {
    config(['yak.sandbox.workspace_path' => '/workspace/']);

    expect(SandboxPath::isWritable($path))->toBe($isWritable);
})->with([
    ['/etc/hosts', false],
    ['/home/yak/notes.md', true],
    ['/home/yakker/x', false],
    ['/workspace/x/a.ts', true],
    ['/home/yak/.bashrc', false],
    ['/home/yak/.profile', false],
    ['/home/yak/.bash_profile', false],
    ['/home/yak/.bash_login', false],
    ['/home/yak/.bash_aliases', false],
    ['/home/yak/.bash_logout', false],
    ['/home/yak/.zshrc', false],
    ['/home/yak/.zshenv', false],
    ['/home/yak/.zprofile', false],
    ['/home/yak/.zlogin', false],
    ['/home/yak/.config', false],
    ['/home/yak/.config/git/config', false],
    ['/home/yak/.ssh', false],
    ['/home/yak/.ssh/authorized_keys2', false],
    ['/home/yak/project/.bashrc', true],
]);

it('shows an image and its committed version, and only the size of one over the cap', function () {
    config(['yak.files.max_image_bytes' => 10]);
    $this->disk->write('workspace/a.png', 'old bytes!');
    $base = $this->disk->commit();
    $this->disk->write('workspace/a.png', 'committed later');
    $this->disk->commit();
    $this->disk->write('workspace/a.png', 'new');
    $this->disk->write('workspace/big.png', str_repeat('b', 11));
    symlink('big.png', "{$this->disk->workspace}/link.png");

    $image = fn (string $path, ?string $sha = null) => $this->files->readImage($this->thread, FileScope::Repository, $path, null, $sha);

    expect($image('a.png'))->toBe(['size' => 3, 'bytes' => 'new'])
        ->and($image('a.png', $base))->toBe(['size' => 10, 'bytes' => 'old bytes!'])
        ->and($image('big.png'))->toBe(['size' => 11, 'bytes' => null])
        ->and($image('link.png'))->toBe(['size' => 11, 'bytes' => null])
        ->and(fn () => $image('big.png', $base))->toThrow(NotFoundHttpException::class);

    config(['yak.files.max_image_bytes' => 9]);
    expect($image('a.png', $base))->toBe(['size' => 10, 'bytes' => null]);
});

it('searches tracked and new files by part of the path and leaves ignored ones out', function () {
    $this->disk->write('workspace/.gitignore', "ignored-order.log\n");
    $this->disk->write('workspace/app/OrderService.php', '');
    $this->disk->commit();
    $this->disk->write('workspace/docs/order notes.md', '');
    $this->disk->write('workspace/ignored-order.log', '');

    expect($this->files->search($this->thread, 'ORDER'))->toBe([
        'matches' => [
            ['name' => 'order notes.md', 'path' => 'docs/order notes.md'],
            ['name' => 'OrderService.php', 'path' => 'app/OrderService.php'],
        ],
        'truncated' => false,
    ])->and($this->files->search($this->thread, 'nothing-like-this'))->toBe(['matches' => [], 'truncated' => false])
        ->and($this->files->search($this->thread, '-e$(x)'))->toBe(['matches' => [], 'truncated' => false]);
});

it('returns the first hundred matches and says when there are more', function () {
    foreach (range(100, 199) as $number) {
        $this->disk->write("workspace/match-{$number}", '');
    }
    $this->disk->commit();

    $all = $this->files->search($this->thread, 'match');
    $this->disk->write('workspace/match-200', '');
    $cut = $this->files->search($this->thread, 'match');

    expect($all['matches'])->toHaveCount(100)
        ->and($all['truncated'])->toBeFalse()
        ->and($cut['matches'])->toHaveCount(100)
        ->and($cut['truncated'])->toBeTrue();
});

it('fails a search when git cannot read the folder', function () {
    expect(fn () => $this->files->search($this->thread, 'a'))->toThrow(SandboxCommandFailed::class, 'A sandbox file command failed.');
});

it('reports a command that timed out without naming its path', function () {
    $sandbox = new FakeSandboxManager;
    app()->instance(SandboxManager::class, $sandbox);
    $sandbox->queueExecResult(new ProcessTimedOutException(
        new SymfonyTimedOut(new SymfonyProcess(['cat', '/workspace/src/Importer.php']), SymfonyTimedOut::TYPE_GENERAL),
        Process::result(),
    ));

    expect(fn () => $this->files->read($this->thread, FileScope::Repository, 'src/Importer.php'))
        ->toThrow(fn (SandboxCommandFailed $failure) => expect($failure->getMessage())->toBe('A sandbox file command timed out.'));
});
