<?php

namespace App\Services\Settings;

use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * The two AGENTS.md files of an installation: one for the team, and one for each person.
 */
class AgentsMd
{
    public const SETTING_KEY = 'yak.agents_md';

    public const MAX_LENGTH = 20000;

    /**
     * @return array{text: string, editedBy: ?string, editedAt: ?string}
     */
    public function team(): array
    {
        $stored = Setting::query()->where('key', self::SETTING_KEY)->first()?->value;
        $stored = is_array($stored) ? $stored : [];

        return [
            'text' => (string) ($stored['text'] ?? ''),
            'editedBy' => $stored['editedBy'] ?? null,
            'editedAt' => $stored['editedAt'] ?? null,
        ];
    }

    /**
     * @return array{text: string, editedBy: ?string, editedAt: ?string}
     */
    public function of(User $user): array
    {
        return [
            'text' => (string) $user->agents_md,
            'editedBy' => null,
            'editedAt' => $user->agents_md_edited_at?->toIso8601String(),
        ];
    }

    public function saveTeam(string $text, User $editor): void
    {
        Setting::query()->updateOrCreate(['key' => self::SETTING_KEY], ['value' => [
            'text' => self::clean($text),
            'editedBy' => $editor->name,
            'editedAt' => Carbon::now()->toIso8601String(),
        ]]);
    }

    public function saveFor(User $user, string $text): void
    {
        $user->forceFill(['agents_md' => self::clean($text), 'agents_md_edited_at' => Carbon::now()])->save();
    }

    private static function clean(string $text): string
    {
        return trim(str_replace(["\r\n", "\r"], "\n", $text));
    }
}
