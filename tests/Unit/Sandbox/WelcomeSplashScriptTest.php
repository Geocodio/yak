<?php

use Symfony\Component\Process\Process;

function welcomeSplashOutput(array $env, string $title = 'Fix the login redirect'): string
{
    $file = tempnam(sys_get_temp_dir(), 'yak-thread');
    file_put_contents($file, "TITLE={$title}\nPUBLIC_ID=k7m2x9qd\nREPO=acme/widgets\nBRANCH=yak/fix-login\nDOCS_URL=https://docs.example/ssh/\n");

    $process = new Process([dirname(__DIR__, 3) . '/ansible/roles/incus/files/yak-motd.sh'], env: $env + ['YAK_THREAD_ENV' => $file, 'NO_COLOR' => false, 'COLORTERM' => false]);
    $process->mustRun();
    unlink($file);

    return $process->getOutput();
}

test('the welcome splash shows the thread in under 20 lines without escape codes on a plain terminal', function (): void {
    $output = welcomeSplashOutput(['TERM' => 'dumb']);

    foreach (['Fix the login redirect', 'k7m2x9qd', 'acme/widgets', 'yak/fix-login', '/workspace', 'https://docs.example/ssh/'] as $value) {
        expect($output)->toContain($value);
    }

    expect(substr_count($output, "\n"))->toBeLessThan(20)
        ->and($output)->not->toContain("\e");
});

test('the welcome splash uses the colours that the terminal has, and none when NO_COLOR is set', function (): void {
    expect(welcomeSplashOutput(['TERM' => 'xterm-256color', 'NO_COLOR' => '1']))->not->toContain("\e")
        ->and(welcomeSplashOutput(['TERM' => 'xterm-256color']))->toContain("\e[38;5;166m")
        ->and(welcomeSplashOutput(['TERM' => 'xterm-256color', 'COLORTERM' => 'truecolor']))->toContain("\e[38;2;196;100;58m");
});

test('the welcome splash truncates a long title and strips escape characters from it', function (): void {
    $output = welcomeSplashOutput(['TERM' => 'dumb'], str_repeat('long ', 40) . "\e[31m");

    expect($output)->toContain('...')
        ->not->toContain("\e")
        ->and(max(array_map(strlen(...), explode("\n", $output))))->toBeLessThan(80);
});
