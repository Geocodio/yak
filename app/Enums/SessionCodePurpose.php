<?php

namespace App\Enums;

/**
 * What a single-use session code buys: the phone's restricted embed session or a Mac's full web session.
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
     * The token the web view's user agent must carry.
     */
    public function userAgentMark(): string
    {
        return match ($this) {
            self::Embed => ' YakApp/',
            self::Desktop => ' YakDesktop/',
        };
    }

    public function kind(): DeviceKind
    {
        return match ($this) {
            self::Embed => DeviceKind::Phone,
            self::Desktop => DeviceKind::Mac,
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
