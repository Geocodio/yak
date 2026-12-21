import type { StackChild } from '@/types/stack';

/** What a person pressed on a sub-thread, and the failure they saw then. */
export type Press = { kind: 'start' | 'close'; failedAt: string | null };

type Start = Pick<StackChild, 'id' | 'state' | 'startFailedAt'>;

/**
 * The sub-threads whose first start failed, and those that start again after a press. A press covers the failure it was
 * made on until the server says something newer, so a second failure shows again.
 */
export function splitStarts<Child extends Start>(children: Child[], presses: Record<string, Press>): { failed: Child[]; starting: Child[]; isClosing: boolean } {
    const isStarting = (child: Child): boolean => {
        const press = presses[child.id];

        return press?.kind === 'start' && (child.startFailedAt === null ? ['starting', 'queued'].includes(child.state) : child.startFailedAt === press.failedAt);
    };
    const failed = children.filter((child) => child.startFailedAt !== null && !isStarting(child));

    return { failed, starting: children.filter(isStarting), isClosing: failed.some((child) => presses[child.id]?.kind === 'close') };
}
