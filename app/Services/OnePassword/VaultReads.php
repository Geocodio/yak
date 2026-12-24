<?php

namespace App\Services\OnePassword;

use App\Models\OnePasswordVault;
use App\Services\Remote\RemoteAudience;
use App\Services\Remote\RemoteRead;

/**
 * What a page may show of a vault: names of items and fields, read by a queued job and cached. Never a value.
 *
 * @phpstan-import-type VaultItem from OnePassword
 * @phpstan-import-type ItemField from OnePassword
 *
 * @phpstan-type Read array{state: 'loading'|'ready'|'failed', data: list<array<string, mixed>>, error: ?string}
 */
final class VaultReads
{
    private const int FRESH_SECONDS = 300;

    /**
     * @return array{state: 'loading'|'ready'|'failed', data: list<VaultItem>, error: ?string}
     */
    public static function items(OnePasswordVault $vault, int $threadId): array
    {
        $vaultRowId = $vault->id;

        return self::shape(RemoteRead::read(self::itemsKey($vault), self::FRESH_SECONDS, static fn (): array => VaultReads::attempt($vaultRowId, fn (OnePasswordVault $vault): array => app(OnePassword::class)->items($vault)), RemoteAudience::forThread($threadId)));
    }

    /**
     * @return array{state: 'loading'|'ready'|'failed', data: list<ItemField>, error: ?string}
     */
    public static function fields(OnePasswordVault $vault, string $itemId, int $threadId): array
    {
        $vaultRowId = $vault->id;

        return self::shape(RemoteRead::read(self::itemsKey($vault) . ':' . $itemId, self::FRESH_SECONDS, static fn (): array => VaultReads::attempt($vaultRowId, fn (OnePasswordVault $vault): array => app(OnePassword::class)->fields($vault, $itemId)), RemoteAudience::forThread($threadId)));
    }

    public static function lookAgain(OnePasswordVault $vault, ?string $itemId): void
    {
        RemoteRead::forget(self::itemsKey($vault));
        RemoteRead::clearRefreshing(self::itemsKey($vault));

        if ($itemId !== null) {
            RemoteRead::forget(self::itemsKey($vault) . ':' . $itemId);
            RemoteRead::clearRefreshing(self::itemsKey($vault) . ':' . $itemId);
        }
    }

    /**
     * A refusal of 1Password is an answer too: the page shows its reason.
     *
     * @internal runs in the queued read
     *
     * @param  callable(OnePasswordVault): list<array<string, mixed>>  $read
     * @return array{data: list<array<string, mixed>>, error: ?string}
     */
    public static function attempt(int $vaultRowId, callable $read): array
    {
        $vault = OnePasswordVault::query()->find($vaultRowId);

        if ($vault === null) {
            return ['data' => [], 'error' => OnePasswordFailed::because('token')->getMessage()];
        }

        try {
            return ['data' => $read($vault), 'error' => null];
        } catch (OnePasswordFailed $failure) {
            return ['data' => [], 'error' => $failure->getMessage()];
        }
    }

    /** A new token starts with an empty list. */
    private static function itemsKey(OnePasswordVault $vault): string
    {
        return "one-password:{$vault->id}:" . substr(hash('sha256', $vault->token . $vault->vault_id), 0, 12);
    }

    /**
     * @param  array{state: string, data: mixed, updatedAt: ?string, error: ?string}  $fetched
     * @return array{state: 'loading'|'ready'|'failed', data: list<mixed>, error: ?string}
     */
    private static function shape(array $fetched): array
    {
        if ($fetched['state'] === 'loading') {
            return ['state' => 'loading', 'data' => [], 'error' => null];
        }

        $error = $fetched['error'] !== null ? OnePasswordFailed::because('unreachable')->getMessage() : ($fetched['data']['error'] ?? null);

        return ['state' => $error === null ? 'ready' : 'failed', 'data' => $fetched['data']['data'] ?? [], 'error' => $error];
    }
}
