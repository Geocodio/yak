<?php

namespace App\Services\Settings;

use App\Enums\WritingStyle;
use App\Models\Thread;
use App\Models\User;
use App\Prompts\AgentsMdRules;
use Illuminate\Support\Carbon;

/**
 * Each person's writing style: a Claude Code output style for the threads they start, like their AGENTS.md.
 */
class WritingStyles
{
    public const MAX_LENGTH = 20000;

    public const NAME_PATTERN = '/^[\pL\pN][\pL\pN _.\-]{0,39}$/uD';

    /** Names Claude Code already uses. A style of one's own under such a name would be shadowed by the built-in one. */
    public const TAKEN_NAMES = ['default', 'concise', 'explanatory', 'learning', 'proactive'];

    /**
     * @return array{style: string, name: string, text: string, editedAt: ?string}
     */
    public function of(User $user): array
    {
        return [
            'style' => ($user->writing_style ?? WritingStyle::Default)->value,
            'name' => (string) $user->writing_style_name,
            'text' => (string) $user->writing_style_text,
            'editedAt' => $user->writing_style_edited_at?->toIso8601String(),
        ];
    }

    public function saveFor(User $user, WritingStyle $style, string $name, string $text): void
    {
        $user->forceFill([
            'writing_style' => $style === WritingStyle::Default ? null : $style,
            'writing_style_name' => trim($name) === '' ? null : trim($name),
            'writing_style_text' => ($text = self::clean($text)) === '' ? null : $text,
            'writing_style_edited_at' => Carbon::now(),
        ])->save();
    }

    /**
     * The output style the runner of this thread starts with, or null for Claude Code's default. `file` is the whole
     * style file for a style of the person's own; a built-in style needs only its name.
     *
     * @return array{name: string, file: ?string}|null
     */
    public function forThread(Thread $thread): ?array
    {
        $person = AgentsMdRules::personOf($thread);
        $style = $person?->writing_style;

        if ($person === null || $style === null || $style === WritingStyle::Default) {
            return null;
        }

        if ($style !== WritingStyle::Custom) {
            return ['name' => (string) $style->builtInName(), 'file' => null];
        }

        $name = (string) $person->writing_style_name;
        $text = (string) $person->writing_style_text;

        if ($text === '' || preg_match(self::NAME_PATTERN, $name) !== 1 || in_array(mb_strtolower($name), self::TAKEN_NAMES, true)) {
            return null;
        }

        // Yak's own instructions on how to work stay; the style changes only how the replies are written.
        $file = "---\nname: \"{$name}\"\ndescription: Writing style from Yak settings\nkeep-coding-instructions: true\n---\n\n{$text}\n";

        return ['name' => $name, 'file' => $file];
    }

    /** A file imported from Claude Code starts with its own front matter, which Yak writes itself. */
    public static function clean(string $text): string
    {
        $text = trim(str_replace(["\r\n", "\r"], "\n", $text));

        return trim((string) preg_replace('/\A---\n.*?\n---(\n|\z)/s', '', $text));
    }
}
