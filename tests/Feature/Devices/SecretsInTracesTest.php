<?php

use App\Services\Devices\DeviceFlow;
use App\Services\Devices\DeviceTokens;
use App\Services\Devices\PairingCodes;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Fails every query on the tables the secret is looked up in, so the lookup throws a QueryException from under the method that holds the secret.
 * Dropping the tables instead would commit the test transaction on MariaDB and strand the schema.
 */
function failDeviceTableQueries(): void
{
    DB::beforeExecuting(function (string $query, array $bindings, Connection $connection): void {
        if (preg_match('/\bdevice(s|_pairing_codes|_authorizations)\b/', $query) === 1) {
            throw new QueryException($connection->getName(), $query, $bindings, new PDOException('SQLSTATE[HY000]: no such table'));
        }
    });
}

it('keeps a bearer token, pairing code and device code out of exception traces', function (Closure $call): void {
    $secret = 'yakdev_' . 'SECRETSECRETSECRETSECRETSECRETSECRET1234';
    failDeviceTableQueries();

    try {
        $call($secret);
        $this->fail('The lookup did not throw.');
    } catch (QueryException $exception) {
        expect($exception->getTraceAsString())->not->toContain(substr($secret, 0, 12))
            ->and(json_encode(array_column($exception->getTrace(), 'args')))->not->toContain('SECRETSECRET');
    }
})->with([
    'DeviceTokens::resolve' => [fn (#[SensitiveParameter] string $secret) => app(DeviceTokens::class)->resolve($secret)],
    'PairingCodes::redeem' => [fn (#[SensitiveParameter] string $secret) => app(PairingCodes::class)->redeem($secret, ['name' => 'n', 'os' => '1', 'model' => 'm', 'app_version' => '1'], null)],
    'DeviceFlow::poll' => [fn (#[SensitiveParameter] string $secret) => app(DeviceFlow::class)->poll($secret)],
]);

it('writes no part of a bearer token to the log when the database is down', function (): void {
    $token = app(DeviceTokens::class)->generate();
    $path = tempnam(sys_get_temp_dir(), 'yaklog');
    config(['logging.default' => 'secretcheck', 'logging.channels.secretcheck' => ['driver' => 'single', 'path' => $path, 'level' => 'debug']]);
    Log::forgetChannel('secretcheck');
    failDeviceTableQueries();

    try {
        $this->getJson('/api/app/v1/me', ['X-Yak-Protocol' => '1', 'Authorization' => "Bearer {$token}"])->assertStatus(503);

        expect((string) file_get_contents($path))->toContain('QueryException')->not->toContain(substr($token, 0, 12));
    } finally {
        @unlink($path);
    }
});
