<?php

namespace App\Services\OnePassword;

use App\Models\OnePasswordVault;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;

/**
 * Reads one person's vault with the `op` command line tool, which is the only way a service account works without a
 * library for PHP. The token travels in the environment of the process, never on its command line. Only jobs call this.
 *
 * @phpstan-type VaultItem array{id: string, title: string, category: string, hosts: list<string>}
 * @phpstan-type ItemField array{id: string, label: string, isSecret: bool}
 */
class OnePassword
{
    private const int TIMEOUT_SECONDS = 25;

    /** Kinds of fields that hold a secret. One-time codes are not a key. */
    private const array SECRET_TYPES = ['CONCEALED', 'SSHKEY'];

    /**
     * The vaults a token reaches. A service account never sees a Private vault.
     *
     * @return list<array{id: string, name: string}>
     *
     * @throws OnePasswordFailed
     */
    public function vaults(#[\SensitiveParameter] string $token): array
    {
        return array_values(array_map(
            fn (array $vault): array => ['id' => (string) ($vault['id'] ?? ''), 'name' => (string) ($vault['name'] ?? '')],
            $this->run($token, ['vault', 'list']),
        ));
    }

    /**
     * Names only: no value of an item leaves 1Password here.
     *
     * @return list<VaultItem>
     *
     * @throws OnePasswordFailed
     */
    public function items(OnePasswordVault $vault): array
    {
        return array_values(array_map(fn (array $item): array => [
            'id' => (string) ($item['id'] ?? ''),
            'title' => Str::limit((string) ($item['title'] ?? ''), 120),
            'category' => (string) ($item['category'] ?? ''),
            'hosts' => array_values(array_filter(array_map(fn (array $url): string => strtolower((string) parse_url((string) ($url['href'] ?? ''), PHP_URL_HOST)), $item['urls'] ?? []))),
        ], $this->ask($vault, ['item', 'list', '--vault', (string) $vault->vault_id])));
    }

    /**
     * The fields of an item: the ones that can be a key first, by how likely they are, then the plain ones that have a value.
     *
     * @return list<ItemField>
     *
     * @throws OnePasswordFailed
     */
    public function fields(OnePasswordVault $vault, string $itemId): array
    {
        $item = $this->ask($vault, ['item', 'get', $itemId, '--vault', (string) $vault->vault_id]);

        return array_map(fn (array $field): array => ['id' => (string) $field['id'], 'label' => Str::limit((string) ($field['label'] ?? $field['id']), 80), 'isSecret' => self::isSecret($field)], [...self::secretFields($item['fields'] ?? []), ...self::plainFields($item['fields'] ?? [])]);
    }

    /**
     * @param  array<string, string>  $also  the id of a field for each variable
     * @return array{value: string, also: list<array{variable: string, value: string, isSecret: bool}>}
     *
     * @throws OnePasswordFailed
     */
    public function read(OnePasswordVault $vault, string $itemId, string $fieldId, array $also = []): array
    {
        $item = $this->ask($vault, ['item', 'get', $itemId, '--vault', (string) $vault->vault_id, '--reveal']);
        $secret = self::secretFields($item['fields'] ?? []);
        $all = [...$secret, ...self::plainFields($item['fields'] ?? [])];
        $value = (string) (array_find($secret, fn (array $field): bool => $field['id'] === $fieldId)['value'] ?? '');

        if ($value === '') {
            throw OnePasswordFailed::because('missing');
        }

        $read = [];

        foreach ($also as $variable => $alsoFieldId) {
            $field = array_find($all, fn (array $field): bool => $field['id'] === $alsoFieldId) ?? throw OnePasswordFailed::because('missing');
            $read[] = ['variable' => $variable, 'value' => (string) ($field['value'] ?? ''), 'isSecret' => self::isSecret($field)];
        }

        return ['value' => $value, 'also' => $read];
    }

    /**
     * @param  list<array<string, mixed>>  $fields
     * @return list<array<string, mixed>>
     */
    private static function secretFields(array $fields): array
    {
        $secret = array_values(array_filter($fields, fn (array $field): bool => isset($field['id']) && self::isSecret($field)));
        $rank = fn (array $field): int => match (true) {
            ($field['purpose'] ?? '') === 'PASSWORD' || in_array($field['id'], ['credential', 'password', 'private_key'], true) => 0,
            preg_match('/key|token|secret/i', (string) ($field['label'] ?? '')) === 1 => 1,
            default => 2,
        };
        usort($secret, fn (array $first, array $second): int => $rank($first) <=> $rank($second));

        return $secret;
    }

    /**
     * Notes are left out: people write keys in them.
     *
     * @param  list<array<string, mixed>>  $fields
     * @return list<array<string, mixed>>
     */
    private static function plainFields(array $fields): array
    {
        return array_values(array_filter($fields, fn (array $field): bool => isset($field['id']) && ! self::isSecret($field) && ($field['type'] ?? '') !== 'OTP' && ($field['purpose'] ?? '') !== 'NOTES' && (string) ($field['value'] ?? '') !== ''));
    }

    /**
     * @param  array<string, mixed>  $field
     */
    private static function isSecret(array $field): bool
    {
        return in_array($field['type'] ?? '', self::SECRET_TYPES, true);
    }

    /**
     * Asks with the stored token, and remembers when 1Password refuses it.
     *
     * @param  list<string>  $arguments
     * @return array<array-key, mixed>
     *
     * @throws OnePasswordFailed
     */
    private function ask(OnePasswordVault $vault, array $arguments): array
    {
        try {
            return $this->run((string) $vault->token, $arguments);
        } catch (OnePasswordFailed $failure) {
            // The check of a new token asks with a vault that is not stored.
            if ($failure->reason === 'token' && $vault->exists) {
                $vault->forceFill(['broken_at' => now()])->save();
            }

            throw $failure;
        }
    }

    /**
     * @param  list<string>  $arguments
     * @return array<array-key, mixed>
     *
     * @throws OnePasswordFailed
     */
    private function run(#[\SensitiveParameter] string $token, array $arguments): array
    {
        // `op` refuses a folder that others can read, and the start of the container opens everything under storage/.
        $home = sys_get_temp_dir() . '/yak-op-' . posix_geteuid();

        if (! is_dir($home)) {
            @mkdir($home, 0700, true);
        }

        $result = Process::timeout(self::TIMEOUT_SECONDS)
            ->env(['OP_SERVICE_ACCOUNT_TOKEN' => $token, 'HOME' => $home, 'XDG_CONFIG_HOME' => $home, 'OP_CONNECT_HOST' => false, 'OP_CONNECT_TOKEN' => false])
            ->run(['op', ...$arguments, '--format', 'json', '--cache=false']);

        if ($result->successful()) {
            $decoded = json_decode($result->output(), true);

            return is_array($decoded) ? $decoded : [];
        }

        $error = strtolower($result->errorOutput());

        throw OnePasswordFailed::because(match (true) {
            $result->exitCode() === 127 || str_contains($error, 'command not found') => 'not_installed',
            preg_match('/rate limit|too many requests|\b429\b/', $error) === 1 => 'limit',
            preg_match("/isn't an item|isn't a vault|not found|\b404\b/", $error) === 1 => 'missing',
            preg_match('/decodesacredentials|invalid credentials|unauthorized|forbidden|authentication|service account (?:is )?(?:deleted|suspended|expired)|token.*(?:invalid|expired)|\b40[13]\b/', $error) === 1 => 'token',
            default => 'unreachable',
        });
    }
}
