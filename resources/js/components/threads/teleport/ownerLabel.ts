import type { TeleportData } from '@/types/threads';

/** The first name of the person whose computer has the thread. */
export const ownerFirstName = (teleport: TeleportData): string => (teleport.ownerName ?? 'its owner').split(' ')[0];

/** The name shown for the machine that owns the thread; only its owner reads the name of the computer. */
export function ownerLabel(teleport: TeleportData): string {
    return teleport.ownerDevice?.name ?? (teleport.ownerName ? `${ownerFirstName(teleport)}'s computer` : 'another computer');
}
