<?php

use App\Services\Datasets\DatasetSandbox;
use App\Services\IncusSandboxManager;
use Symfony\Component\Process\Process;

beforeEach(function (): void {
    $this->folder = sys_get_temp_dir() . '/yak-scripts-' . bin2hex(random_bytes(6));
    mkdir($this->folder);
});

afterEach(function (): void {
    (new Process(['rm', '-rf', $this->folder]))->mustRun();
});

/** @param array<string, string> $environment */
function dataSetupRun(array $command, array $environment = []): Process
{
    $process = new Process($command, env: $environment);
    $process->run();

    return $process;
}

it('checks out the newest default branch commit over an old checkout or loose files', function (): void {
    $origin = "{$this->folder}/origin";
    $git = fn (string $path, string ...$arguments): string => trim(dataSetupRun(['git', '-c', 'user.name=t', '-c', 'user.email=t@t.test', '-C', $path, ...$arguments])->getOutput());
    $commit = function (string $content) use ($origin, $git): void {
        file_put_contents("{$origin}/data.txt", $content);
        $git($origin, 'add', '-A');
        $git($origin, 'commit', '-q', '-m', $content);
    };
    dataSetupRun(['git', 'init', '-q', '-b', 'main', $origin]);
    $commit('one');
    dataSetupRun(['git', 'clone', '-q', $origin, "{$this->folder}/clone"]);
    $commit('two');
    file_put_contents("{$this->folder}/clone/data.txt", 'local');
    file_put_contents("{$this->folder}/clone/untracked.txt", 'x');
    mkdir("{$this->folder}/loose");
    file_put_contents("{$this->folder}/loose/leftover.txt", 'x');
    $script = (new ReflectionClassConstant(DatasetSandbox::class, 'CHECKOUT'))->getValue();

    foreach (['clone', 'loose'] as $work) {
        $result = dataSetupRun(['sh', '-c', $script, 'sh', $origin, 'main', "{$this->folder}/{$work}"]);

        expect(trim($result->getOutput()))->toBe($git($origin, 'rev-parse', 'HEAD'))
            ->and(file_get_contents("{$this->folder}/{$work}/data.txt"))->toBe('two')
            ->and(glob("{$this->folder}/{$work}/*"))->toBe(["{$this->folder}/{$work}/data.txt"]);
    }
});

it('syncs the version the store names with the S3 script, and stops on anything else', function (): void {
    mkdir("{$this->folder}/bin");
    file_put_contents("{$this->folder}/bin/aws", "#!/bin/sh\nif [ \"\$2\" = cp ]; then printf '%s' \"\$FAKE_VERSION\"; exit 0; fi\necho \"\$@\" >> \"\$FAKE_RECORD\"\n");
    chmod("{$this->folder}/bin/aws", 0755);
    $record = "{$this->folder}/calls";
    $run = fn (string $version, string $path): Process => dataSetupRun(['/bin/bash', dirname(__DIR__, 3) . '/resources/scripts/dataset-s3.sh'], [
        'PATH' => $path, 'FAKE_VERSION' => $version, 'FAKE_RECORD' => $record,
        'YAK_DATA_DIR' => '/data/volume', 'YAK_DATA_S3_BUCKET' => 'datasets', 'YAK_DATA_S3_ENDPOINT' => 'https://storage.test',
        'YAK_DATA_S3_REGION' => 'us-east-1', 'YAK_DATA_S3_PREFIX' => 'data/acme', 'YAK_DATA_S3_VERSION_KEY' => 'data/acme/CURRENT',
    ]);
    $path = "{$this->folder}/bin:/usr/bin:/bin";

    foreach ([['bad version!', $path, '1 to 64 letters'], ['', $path, '1 to 64 letters'], ['v7', '/usr/bin:/bin', 'AWS command line tool']] as [$version, $searchPath, $message]) {
        $failed = $run($version, $searchPath);

        expect($failed->getExitCode())->toBe(1)
            ->and($failed->getErrorOutput())->toContain($message)
            ->and(file_exists($record))->toBeFalse();
    }

    expect($run("v7\nignored", $path)->getExitCode())->toBe(0)
        ->and(file_get_contents($record))->toContain('s3 sync s3://datasets/data/acme/v7/ /data/volume/ --delete');
});

it('proves the git credentials are gone by its exit status', function (): void {
    $script = str_replace('/home/yak', $this->folder, IncusSandboxManager::CLEAR_CREDENTIALS);
    $environment = ['HOME' => $this->folder, 'GIT_CONFIG_NOSYSTEM' => '1'];
    $token = "{$this->folder}/.config/yak/gh-token";
    mkdir(dirname($token), 0777, true);

    foreach (['' => 0, "[credential \"https://github.com\"]\n\thelper = foo\n" => 0, "[broken\n" => 1] as $gitConfig => $exitCode) {
        file_put_contents($token, 'token');
        file_put_contents("{$this->folder}/.gitconfig", $gitConfig);

        expect(dataSetupRun(['sh', '-c', $script], $environment)->getExitCode())->toBe($exitCode, $gitConfig)
            ->and(file_exists($token))->toBeFalse();
    }
});
