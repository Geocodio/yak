<?php

namespace App\Services\ClaudeAccounts;

use App\DataTransferObjects\AccountValidation;
use App\Enums\ClaudeAccountKind;
use App\Enums\ClaudeAccountStatus;
use App\Models\ClaudeAccount;
use Illuminate\Support\Str;
use Throwable;

/**
 * Proves a pasted credential works by running one Haiku turn on the host.
 * The proxy resolves a placeholder to an account through
 * the database, so the secret lives on a throwaway account row for the length
 * of the check.
 */
class ClaudeAccountValidator
{
    public function __construct(private readonly HostClaudeTurn $hostTurn) {}

    public function validate(ClaudeAccountKind $kind, string $secret): AccountValidation
    {
        $account = ClaudeAccount::query()->create([
            'name' => 'validation-' . Str::lower(Str::random(12)),
            'kind' => $kind,
            'secret' => $secret,
            'status' => ClaudeAccountStatus::Invalid,
            'owner_user_id' => null,
            'validated_at' => null,
        ]);

        try {
            $result = $this->hostTurn->run($account, 'validation-' . $account->id, 'haiku', ['--output-format', 'json']);

            $decoded = json_decode($result->output(), true);

            if ($result->successful() && is_array($decoded) && ($decoded['is_error'] ?? true) === false) {
                return new AccountValidation(true);
            }

            $text = is_array($decoded) && isset($decoded['result']) && is_string($decoded['result'])
                ? $decoded['result']
                : trim($result->output() . "\n" . $result->errorOutput());

            return new AccountValidation(false, $this->describeFailure($kind, $text, $secret));
        } catch (Throwable $exception) {
            return new AccountValidation(false, $this->describeFailure($kind, $exception->getMessage(), $secret, thrown: true));
        } finally {
            $account->delete();
        }
    }

    private function describeFailure(ClaudeAccountKind $kind, string $output, string $secret, bool $thrown = false): string
    {
        $message = trim(str_replace($secret, '[redacted]', $output));

        if ($thrown || $message === '') {
            return 'Yak could not reach Claude to check it (the request timed out). Nothing was saved. Try again in a minute.';
        }

        if (preg_match('/\b401\b|authentication|unauthorized|invalid (x-api-key|api key|token|bearer)/i', $message) === 1) {
            return $kind === ClaudeAccountKind::SetupToken
                ? 'Claude rejected this token (401). It may have been revoked or may have expired. Run claude setup-token again and paste the new one.'
                : 'Claude rejected this key (401). It may have been revoked, or it belongs to a workspace without access to Haiku. Check it in the Anthropic Console.';
        }

        return mb_substr($message, 0, 300);
    }
}
