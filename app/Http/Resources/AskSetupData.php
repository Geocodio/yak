<?php

namespace App\Http\Resources;

use App\Models\Repository;
use App\Models\User;
use App\Services\ClaudeAccounts\ClaudeAccountResolver;

/**
 * What the conversation needs besides its questions: the account it runs on and where a new thread can start. Mirrored
 * by resources/js/types/ask.ts.
 */
final class AskSetupData
{
    /**
     * @return array{accountName: ?string, repositories: list<array{slug: string, name: string, isPublic: bool}>, defaultRepository: ?string, isPrivateByDefault: bool, keepDays: int}
     */
    public static function for(User $person): array
    {
        $repositories = Repository::query()->selectable()->where('is_active', true)->orderBy('slug')->get();
        $lastPick = $person->last_thread_picks['repo'] ?? null;
        $default = $repositories->firstWhere('slug', $lastPick) ?? $repositories->firstWhere('is_default', true) ?? ($repositories->count() === 1 ? $repositories->first() : null);

        return [
            'accountName' => app(ClaudeAccountResolver::class)->forConversation($person)?->name,
            'repositories' => array_values($repositories->map(fn (Repository $repository): array => ['slug' => (string) $repository->slug, 'name' => (string) $repository->name, 'isPublic' => $repository->isPublicOnGitHub()])->all()),
            'defaultRepository' => $default?->slug,
            'isPrivateByDefault' => $person->default_thread_visibility->value === 'private',
            'keepDays' => (int) config('yak.ask.keep_days'),
        ];
    }

    /**
     * The account the person picked, null for the shared one, and the account the next question runs on.
     *
     * @return array{pickedAccountId: ?int, accountId: ?int}
     */
    public static function account(User $person): array
    {
        $account = app(ClaudeAccountResolver::class)->forConversation($person);

        return ['pickedAccountId' => $account?->id === $person->ask_claude_account_id ? $person->ask_claude_account_id : null, 'accountId' => $account?->id];
    }
}
