<?php

namespace App\Jobs\Settings;

use App\Channels\Linear\OAuthService;
use App\Jobs\Concerns\ReportsToActionRun;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Finishes the Linear OAuth connect: trades the authorization code for tokens and reads the workspace. The
 * request already checked the OAuth state. The code is single use and sits only in this job's encrypted
 * payload; it never reaches a log or the run.
 */
class ConnectLinearJob implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable, ReportsToActionRun;

    public const RUN_KIND = 'linear.connect';

    public int $tries = 1;

    public int $timeout = 60;

    public function __construct(
        #[\SensitiveParameter] private readonly string $code,
        public readonly int $userId,
        public readonly int $actionRunId,
    ) {
        $this->onQueue('default');
    }

    public function handle(OAuthService $service): void
    {
        $run = $this->run();
        $run?->heartbeat('Reading your workspace');

        try {
            $connection = $service->exchangeCode($this->code, $this->userId);
        } catch (Throwable $exception) {
            Log::warning('Linear connect failed', ['exception' => $exception::class]);
            $run?->fail('Could not complete Linear connection: ' . mb_substr(str_replace($this->code, '[hidden]', $exception->getMessage()), 0, 200));

            return;
        }

        $run?->succeed(['workspaceName' => $connection->workspace_name]);
    }
}
