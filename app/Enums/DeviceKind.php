<?php

namespace App\Enums;

enum DeviceKind: string
{
    case Computer = 'computer';
    case Phone = 'phone';
    case Mac = 'mac';

    /**
     * Phones and Macs sign in to the app API; a computer uses the CLI API.
     */
    public function usesApp(): bool
    {
        return $this !== self::Computer;
    }

    /**
     * The word the person sees for this kind of device.
     */
    public function noun(): string
    {
        return match ($this) {
            self::Computer => 'computer',
            self::Phone => 'phone',
            self::Mac => 'Mac',
        };
    }
}
