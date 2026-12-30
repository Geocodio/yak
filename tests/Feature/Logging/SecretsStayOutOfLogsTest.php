<?php

use App\Logging\RedactSecretsTap;
use App\Models\ClaudeAccount;
use App\Models\TaskLog;
use App\Models\YakTask;
use App\Services\TaskLogger;
use App\Services\Threads\AuthProxyPlaceholders;
use App\Services\Threads\CredentialSocketServer;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Monolog\Handler\TestHandler;

it('keeps secrets out of the task log, the log record and the refusals of the credential socket', function () {
    $account = ClaudeAccount::factory()->create();
    $secret = $account->secret;
    $task = YakTask::factory()->create();
    $channel = Log::channel('yak');
    $handler = new TestHandler;
    $channel->getLogger()->pushHandler($handler);
    (new RedactSecretsTap)($channel);

    $exception = new RuntimeException('auth failed for ' . $secret . ' and yakph-' . str_repeat('B', 43));
    $log = TaskLogger::error($task, "failed with sk-ant-oat01-abcdefghijklmnop for {$secret}", ['token' => 'yakph-' . str_repeat('A', 43), 'error' => $exception->getMessage()]);
    $channel->error('boom sk-ant-api03-abcdefghijkl', ['exception' => $exception]);

    $row = TaskLog::find($log->id);
    $records = $handler->getRecords();
    $record = end($records);
    foreach ([$row->message . json_encode($row->metadata), $record->message . json_encode($record->context)] as $written) {
        expect($written)->toContain('[redacted]')
            ->not->toContain($secret)
            ->not->toContain('sk-ant')
            ->not->toContain('yakph-A')
            ->not->toContain('yakph-B');
    }
    expect($record->context['exception'])->toStartWith('RuntimeException: auth failed for');

    $directory = sys_get_temp_dir() . '/yk' . getmypid() . '-' . Str::random(6);
    mkdir($directory, 0700);
    chgrp($directory, posix_getegid());
    chmod($directory, 02770);
    $path = $directory . '/redeem.sock';
    $uid = posix_geteuid();
    $placeholders = app(AuthProxyPlaceholders::class);
    $placeholder = $placeholders->issue('run:1', $account, '172.20.0.5');
    $ask = function (string $candidate, int $allowedUid) use ($placeholders, $path, $uid): string {
        $server = new CredentialSocketServer($placeholders, fn (): int => $allowedUid);
        $server->listen($path, $uid, $uid, posix_getegid());
        $client = stream_socket_client('unix://' . $path, $code, $message, 2);
        fwrite($client, json_encode(['placeholder' => $candidate, 'container_ip' => '172.20.0.5']) . "\n");
        $server->serve(500_000);
        $reply = (string) fgets($client);
        fclose($client);
        $server->close();

        return $reply;
    };

    $forbidden = $ask($placeholder, $uid + 1);
    $unknown = $ask('yakph-' . str_repeat('A', 43), $uid);
    @unlink($path);
    @rmdir($directory);

    expect($forbidden)->toContain('forbidden')->not->toContain($secret)
        ->and($unknown)->toContain('unknown')->not->toContain($secret);
});
