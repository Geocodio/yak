<?php

namespace App\DataTransferObjects;

use App\Enums\LookFont;
use App\Enums\LookMode;
use App\Enums\ThemePreset;

/**
 * A person's look as this release reads it from `users.look`. Reading is tolerant: each field stands alone, and it never
 * throws or writes back, so a document from another release still opens.
 */
final readonly class Look
{
    public const VERSION = 1;

    /** The keys of the stored document that this release knows. A save and a reset keep every other key. */
    public const KEYS = ['version', 'theme', 'font', 'mode'];

    public function __construct(
        public ThemePreset $theme = ThemePreset::Yak,
        public LookFont $font = LookFont::Plex,
        public LookMode $mode = LookMode::System,
    ) {}

    public static function read(mixed $stored): self
    {
        if (! is_array($stored) || self::isNewer($stored)) {
            return new self;
        }

        $value = fn (string $key): string => is_string($stored[$key] ?? null) ? $stored[$key] : '';

        return new self(
            ThemePreset::tryFrom($value('theme')) ?? ThemePreset::Yak,
            LookFont::tryFrom($value('font')) ?? LookFont::Plex,
            LookMode::tryFrom($value('mode')) ?? LookMode::System,
        );
    }

    /** A later release wrote the document, so this one must not change it. */
    public static function isNewer(mixed $stored): bool
    {
        return is_array($stored) && is_numeric($stored['version'] ?? null) && $stored['version'] > self::VERSION;
    }

    public function isDefault(): bool
    {
        return $this->theme === ThemePreset::Yak && $this->font === LookFont::Plex && $this->mode === LookMode::System;
    }

    /**
     * The side that shows; null when the page follows the computer.
     *
     * @return 'light'|'dark'|null
     */
    public function side(): ?string
    {
        return $this->theme->side() ?? match ($this->mode) {
            LookMode::System => null,
            LookMode::Light => 'light',
            LookMode::Dark => 'dark',
        };
    }

    /**
     * @return array{theme: string, font: string, mode: string}
     */
    public function toArray(): array
    {
        return ['theme' => $this->theme->value, 'font' => $this->font->value, 'mode' => $this->mode->value];
    }
}
