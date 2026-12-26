<?php

namespace App\Http\Resources;

use App\Models\OnePasswordVault;
use App\Models\Thread;
use App\Models\ThreadSecret;
use App\Models\ThreadSecretRequest;
use App\Models\User;
use App\Services\OnePassword\ItemMatch;
use App\Services\OnePassword\VaultReads;
use App\Services\Remote\ActionRuns;
use App\Services\Threads\Secrets\ThreadSecrets;
use App\Services\Threads\ThreadAccess;

/**
 * The cards that ask for a key, and the keys a thread has. No value ever reaches a page, and the names in a vault only
 * reach the person who owns it. Mirrored by resources/js/types/threadSecrets.ts.
 *
 * @phpstan-import-type VaultItem from \App\Services\OnePassword\OnePassword
 *
 * @phpstan-type SecretVault array{state: 'loading'|'ready'|'failed', name: string, error: ?string, items: list<array{id: string, title: string}>, item: array{id: string, title: string}|null, fieldsState: 'loading'|'ready'|'failed', fields: list<array{id: string, label: string, isSecret: bool}>, fieldId: ?string, also: list<array{variable: string, fieldId: ?string}>}
 * @phpstan-type SecretRequestCard array{id: int, label: string, reason: string, personName: ?string, isForViewer: bool, variable: string, hosts: list<string>, visibleBecause: ?string, also: list<string>, isPublicRepo: bool, hasBrokenVault: bool, vault: SecretVault|null, run: array{id: int, kind: string, status: 'pending'|'done'|'failed', message: ?string, result: array<string, mixed>|null, startedAt: string, finishedAt: ?string}|null}
 * @phpstan-type SharedSecret array{id: int, label: string, variable: string, isHidden: bool, hosts: list<string>, isForPersonOnly: bool, personName: ?string, at: string, canRemove: bool}
 */
final class ThreadSecretsData
{
    /**
     * @return list<SecretRequestCard>
     */
    public static function requests(Thread $thread, User $viewer): array
    {
        $cards = ThreadSecretRequest::query()->with('user')->where('thread_id', $thread->id)->where('state', 'open')->orderBy('id')->get();

        if ($cards->isEmpty()) {
            return [];
        }

        $canAnswer = app(ThreadAccess::class)->canDrive($viewer, $thread);
        $vault = $cards->contains('user_id', $viewer->id) ? OnePasswordVault::query()->where('user_id', $viewer->id)->first() : null;

        $shown = [];

        foreach ($cards as $card) {
            $shown[] = self::card($thread, $card, $canAnswer && $card->user_id === $viewer->id, $vault);
        }

        return $shown;
    }

    /**
     * @return SecretRequestCard
     */
    private static function card(Thread $thread, ThreadSecretRequest $card, bool $isForViewer, ?OnePasswordVault $vault): array
    {
        $run = $isForViewer ? ActionRuns::latest($thread, $card->runKind()) : null;

        return [
            'id' => $card->id,
            'label' => $card->label,
            'reason' => $card->reason,
            'personName' => $card->user?->name,
            'isForViewer' => $isForViewer,
            'variable' => $card->variable,
            'hosts' => $card->hosts,
            'visibleBecause' => $card->visible_because,
            'also' => $card->also,
            'isPublicRepo' => $thread->hasPublicRepoLimits(),
            'hasBrokenVault' => $isForViewer && $vault?->broken_at !== null,
            'vault' => $isForViewer && $vault !== null && $vault->isUsable() ? self::vault($vault, $card) : null,
            'run' => $run === null ? null : ActionRunData::for($run),
        ];
    }

    /**
     * @return SecretVault
     */
    private static function vault(OnePasswordVault $vault, ThreadSecretRequest $card): array
    {
        $items = VaultReads::items($vault, $card->thread_id);
        $item = array_find($items['data'], fn (array $item): bool => $item['id'] === $card->chosen_item_id)
            ?? ItemMatch::best($items['data'], $card->label, $card->variable, $card->hosts);
        $fields = $item === null ? null : VaultReads::fields($vault, $item['id'], $card->thread_id);

        return [
            'state' => $items['state'],
            'name' => (string) $vault->name,
            'error' => $items['error'] ?? $fields['error'] ?? null,
            'items' => array_map(fn (array $entry): array => ['id' => $entry['id'], 'title' => $entry['title']], $items['data']),
            'item' => $item === null ? null : ['id' => $item['id'], 'title' => $item['title']],
            'fieldsState' => $fields['state'] ?? 'ready',
            'fields' => $fields['data'] ?? [],
            ...ItemMatch::fields($fields['data'] ?? [], $card->variable, $card->also, $card->hosts !== []),
        ];
    }

    /**
     * @return list<SharedSecret>
     */
    public static function shared(Thread $thread, User $viewer): array
    {
        $secrets = app(ThreadSecrets::class)->activeFor($thread);

        if ($secrets->isEmpty()) {
            return [];
        }

        $secrets->load('user');
        $isOwner = app(ThreadAccess::class)->isOwner($viewer, $thread->rootThread());

        return array_values($secrets->map(fn (ThreadSecret $secret): array => [
            'id' => $secret->id,
            'label' => $secret->label,
            'variable' => $secret->variable,
            'isHidden' => $secret->isHidden(),
            'hosts' => $secret->hosts,
            'isForPersonOnly' => $secret->audience === 'person',
            'personName' => $secret->user?->name,
            'at' => $secret->created_at->toIso8601String(),
            'canRemove' => $isOwner || $secret->user_id === $viewer->id,
        ])->all());
    }
}
