<?php

namespace App\Enums;

enum LookFont: string
{
    case Plex = 'plex';
    case System = 'system';
    case Inter = 'inter';

    public function label(): string
    {
        return match ($this) {
            self::Plex => 'IBM Plex Sans',
            self::System => 'System font',
            self::Inter => 'Inter',
        };
    }

    /**
     * The fonts for text and for code; null for Plex, which the stylesheet sets itself.
     *
     * @return array{sans: string, mono: string}|null
     */
    public function stacks(): ?array
    {
        return match ($this) {
            self::Plex => null,
            self::System => [
                'sans' => "ui-sans-serif, system-ui, -apple-system, 'Segoe UI', Roboto, sans-serif",
                'mono' => 'ui-monospace, SFMono-Regular, Menlo, Consolas, monospace',
            ],
            self::Inter => [
                'sans' => 'Inter, ui-sans-serif, system-ui, sans-serif',
                'mono' => "'JetBrains Mono', ui-monospace, Menlo, monospace",
            ],
        };
    }
}
