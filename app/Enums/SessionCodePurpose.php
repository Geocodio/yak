<?php

namespace App\Enums;

/**
 * What a single-use session code buys: the phone's restricted embed session or the full web session of a Mac or a phone.
 */
enum SessionCodePurpose: string
{
    case Embed = 'embed';
    case Desktop = 'desktop';

    public function prefix(): string
    {
        return match ($this) {
            self::Embed => 'yakweb_',
            self::Desktop => 'yakmac_',
        };
    }

    /**
     * The tokens of which the web view's user agent must carry one.
     *
     * @return list<string>
     */
    public function userAgentMarks(): array
    {
        return match ($this) {
            self::Embed => [' YakApp/'],
            self::Desktop => [' YakDesktop/', ' YakApp/'],
        };
    }

    public function admits(DeviceKind $kind): bool
    {
        return match ($this) {
            self::Embed => $kind === DeviceKind::Phone,
            self::Desktop => $kind->usesApp(),
        };
    }

    /**
     * Each purpose has its own key space, so a code of one purpose is unknown to the other.
     */
    public function cacheKeyPrefix(): string
    {
        return match ($this) {
            self::Embed => 'app-embed-code:',
            self::Desktop => 'desktop-code:',
        };
    }
}
