<?php

use App\DataTransferObjects\AccountValidation;
use App\Enums\ClaudeAccountKind;
use App\Models\ClaudeAccount;
use App\Services\ClaudeAccounts\ClaudeAccountValidator;
use App\Services\Threads\AuthProxyPlaceholders;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Facades\Process;
use Symfony\Component\Process\Exception\ProcessTimedOutException as SymfonyTimeout;
use Symfony\Component\Process\Process as SymfonyProcess;

const VALIDATION_SECRET = 'sk-ant-oat01-supersecretvalue1234567890';

beforeEach(function () {
    $placeholders = Mockery::mock(AuthProxyPlaceholders::class);
    $placeholders->shouldReceive('issue')->once()->andReturnUsing(function (string $subject, ClaudeAccount $account, string $ip): string {
        $this->issued = ['subject' => $subject, 'ip' => $ip, 'secret' => $account->secret, 'rowExists' => ClaudeAccount::query()->whereKey($account->id)->exists()];

        return 'yakph-placeholder';
    });
    $placeholders->shouldReceive('revoke')->once()->andReturnUsing(function (string $subject): void {
        $this->revoked = $subject;
    });
    app()->instance(AuthProxyPlaceholders::class, $placeholders);
    $this->check = fn (): AccountValidation => app(ClaudeAccountValidator::class)->validate(ClaudeAccountKind::SetupToken, VALIDATION_SECRET);
});

it('accepts a credential after one Haiku turn that only ever sees a placeholder', function () {
    putenv('YAK_LEAK_CANARY=leak');
    Process::fake(['*' => Process::result('{"is_error":false,"result":"OK"}')]);

    try {
        expect(($this->check)()->valid)->toBeTrue();
    } finally {
        putenv('YAK_LEAK_CANARY');
    }

    expect($this->issued)->toMatchArray(['ip' => AuthProxyPlaceholders::VALIDATION_BINDING, 'secret' => VALIDATION_SECRET, 'rowExists' => true])
        ->and($this->revoked)->toBe($this->issued['subject'])
        ->and(ClaudeAccount::query()->count())->toBe(0);
    Process::assertRan(function ($process): bool {
        $env = $process->environment;

        return $env['YAK_LEAK_CANARY'] === false
            && $env['CLAUDE_CODE_OAUTH_TOKEN'] === 'yakph-placeholder'
            && ! in_array(VALIDATION_SECRET, $env, true)
            && ! is_dir($env['HOME'])
            && ! is_dir($env['CLAUDE_CONFIG_DIR'])
            && $process->command === ['claude', '-p', '--model', 'haiku', '--max-turns', '1', '--output-format', 'json', 'Reply with OK'];
    });
});

it('rejects a failed turn with a short error that never holds the secret, and keeps no account', function (Closure $answer, string $error) {
    Process::fake(['*' => $answer]);

    $result = ($this->check)();

    expect($result->valid)->toBeFalse()
        ->and($result->error)->toContain($error)
        ->and($result->error)->not->toContain(VALIDATION_SECRET)
        ->and(mb_strlen($result->error))->toBeLessThanOrEqual(300)
        ->and(ClaudeAccount::query()->count())->toBe(0);
})->with([
    'error result' => [fn () => Process::result('{"is_error":true,"result":"Invalid API key, 401"}'), '401'],
    'non-zero exit' => [fn () => Process::result('{"is_error":false}', 'boom', 1), 'boom'],
    'secret echoed' => [fn () => Process::result('{"is_error":true,"result":"bad credential ' . VALIDATION_SECRET . ' end"}'), 'bad credential [redacted] end'],
    'long error' => [fn () => Process::result('{"is_error":true,"result":"' . str_repeat('x', 900) . '"}'), str_repeat('x', 300)],
    'timeout' => [fn () => throw new ProcessTimedOutException(new SymfonyTimeout(new SymfonyProcess(['claude']), SymfonyTimeout::TYPE_GENERAL), Process::result()), 'could not reach Claude'],
]);
