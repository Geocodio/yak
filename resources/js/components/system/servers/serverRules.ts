import type { Server, TemplateCopy } from '@/types/servers';

const SHOWN_COPIES = 8;

export function stateBadge(server: Pick<Server, 'state' | 'problem'>): { label: string; tone: 'ok' | 'info' | 'warn' | 'fail'; dot: string } {
    switch (server.state) {
        case 'active':
            return { label: 'Active', tone: 'ok', dot: 'bg-ok' };
        case 'preparing':
            return { label: 'Getting ready', tone: 'info', dot: 'bg-info' };
        case 'problem': {
            // "2 template copies failed" starts with its count; a full disk is one problem.
            const count = Number.parseInt(server.problem ?? '', 10) || 1;

            return { label: `Active, ${count} ${count === 1 ? 'problem' : 'problems'}`, tone: 'warn', dot: 'bg-warn' };
        }
        case 'unreachable':
            return { label: 'Not reachable', tone: 'fail', dot: 'bg-fail' };
        case 'never':
            return { label: 'No contact yet', tone: 'warn', dot: 'bg-warn' };
    }
}

export function awakeLine(server: Pick<Server, 'awake' | 'awakeCap' | 'placesSandboxes'>): string {
    return server.placesSandboxes ? `${server.awake} of ${server.awakeCap} sandboxes awake` : 'Yak does not place sandboxes here yet.';
}

export function meterTone(percent: number): string {
    return percent > 90 ? 'bg-fail' : percent >= 75 ? 'bg-warn' : 'bg-ok';
}

/** A long list keeps every copy that needs attention and fills up with the newest ready ones, in the order of the server. */
export function shortList(copies: TemplateCopy[]): TemplateCopy[] {
    if (copies.length <= SHOWN_COPIES) {
        return copies;
    }

    const room = Math.max(0, SHOWN_COPIES - copies.filter((copy) => copy.state !== 'ready').length);
    const newest = new Set(
        copies
            .filter((copy) => copy.state === 'ready')
            .sort((first, second) => (second.at ?? '').localeCompare(first.at ?? ''))
            .slice(0, room),
    );

    return copies.filter((copy) => copy.state !== 'ready' || newest.has(copy));
}
