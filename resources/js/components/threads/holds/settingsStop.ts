import type { TranscriptEntry } from '@/types/thread-events';
import { toolLabel } from '../conversation/projectConversation.ts';

/** The heartbeats of a reset, in the order of the three steps the card ticks off. */
export const RESET_STEPS = ['Restoring the settings file', 'Ending the held steps', 'Starting a fresh session'] as const;

/** How many reset steps are done while a pending reset says `message`; the one after them runs. */
export function resetStepsDone(message: string | null): number {
    return Math.max(RESET_STEPS.indexOf(message as (typeof RESET_STEPS)[number]), 0);
}

/** A tool call as the card names it, such as “Edit .claude/settings.json”, or null while its call is not loaded. */
export function stepLabel(entries: TranscriptEntry[], toolUseId: string): string | null {
    for (const entry of entries) {
        if (entry.role !== 'assistant') {
            continue;
        }

        for (const block of entry.blocks) {
            if (block.type === 'tool_use' && block.id === toolUseId) {
                const label = toolLabel(block).replaceAll('/workspace/', '');
                const text = label === block.name ? label : `${block.name} ${label}`;

                return text.length > 80 ? `${text.slice(0, 79)}…` : text;
            }
        }
    }

    return null;
}
