<?php

namespace App\Services\ClaudeAccounts;

use App\Models\ClaudeAccount;
use App\Services\Threads\AuthProxyPlaceholders;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Throwable;

/**
 * Runs one tiny Claude turn on the host, on the given account, in throwaway directories. The process environment only
 * ever holds a placeholder, which the auth proxy resolves to the account.
 */
class HostClaudeTurn
{
    public const TIMEOUT_SECONDS = 120;

    public function __construct(private readonly AuthProxyPlaceholders $placeholders) {}

    /**
     * @param  string  $subject  starts with `validation-`, the only subjects the proxy accepts from the host
     * @param  list<string>  $outputOptions
     *
     * @throws Throwable when the process cannot run or times out
     */
    public function run(ClaudeAccount $account, string $subject, string $model, array $outputOptions): ProcessResult
    {
        $homeDirectory = $this->makeTemporaryDirectory();
        $configDirectory = $this->makeTemporaryDirectory();

        try {
            $placeholder = $this->placeholders->issue($subject, $account, AuthProxyPlaceholders::VALIDATION_BINDING);

            return Process::timeout(self::TIMEOUT_SECONDS)
                ->env($this->environment($placeholder, $homeDirectory, $configDirectory))
                ->run(['claude', '-p', '--model', $model, '--max-turns', '1', ...$outputOptions, 'Reply with OK']);
        } finally {
            try {
                $this->placeholders->revoke($subject);
            } catch (Throwable) {
                // The placeholder expires on its own within minutes.
            }

            File::deleteDirectory($homeDirectory);
            File::deleteDirectory($configDirectory);
        }
    }

    /**
     * Symfony inherits the parent environment unless a variable is set to
     * false, so every inherited name is cleared before the allowed ones are set.
     *
     * @return array<string, string|false>
     */
    private function environment(string $placeholder, string $homeDirectory, string $configDirectory): array
    {
        $cleared = array_fill_keys(array_keys(getenv()), false);

        return [
            ...$cleared,
            'PATH' => (string) getenv('PATH'),
            'HOME' => $homeDirectory,
            'CLAUDE_CONFIG_DIR' => $configDirectory,
            'ANTHROPIC_BASE_URL' => (string) config('yak.threads.auth_proxy_url'),
            'CLAUDE_CODE_OAUTH_TOKEN' => $placeholder,
            'CLAUDE_CODE_DISABLE_NONESSENTIAL_TRAFFIC' => '1',
        ];
    }

    private function makeTemporaryDirectory(): string
    {
        $path = sys_get_temp_dir() . '/yak-account-' . bin2hex(random_bytes(8));
        File::ensureDirectoryExists($path, 0700);

        return $path;
    }
}
