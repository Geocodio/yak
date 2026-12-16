import { ChevronDown, Plus } from 'lucide-react';
import { useState } from 'react';
import { cn } from '@geocodio/console-ui';
import type { ApiRequestItem } from '@/types/api-requests';
import { methodTone, statusTone } from './methodTone';

export const NEW_REQUEST = 'new';

type Group = { id: string; label: string; items: ApiRequestItem[]; };

/** Yak's requests, then the person's own, then one group for each other person who sent one. */
function groupsOf(requests: ApiRequestItem[], meId: number | null): Group[] {
    const others = new Map<number, Group>();

    for (const request of requests) {
        const author = request.createdByUser;

        if (request.createdBy === 'person' && author !== null && author.id !== meId && !others.has(author.id)) {
            others.set(author.id, { id: String(author.id), label: `Sent by ${author.name}`, items: [] });
        }
    }

    const groups: Group[] = [
        { id: 'yak', label: 'Sent by Yak', items: [] },
        { id: 'you', label: 'Sent by you', items: [] },
        ...others.values(),
    ];

    for (const request of requests) {
        const group = request.createdBy === 'yak' ? groups[0] : (groups.find((candidate) => candidate.id === String(request.createdByUser?.id)) ?? groups[1]);
        group.items.push(request);
    }

    return groups;
}

type Props = {
    requests: ApiRequestItem[];
    meId: number | null;
    selectedId: string | null;
    /** True while a new request is being made, so that it has a row. */
    hasNewRequest: boolean;
    isChanged: (requestId: string) => boolean;
    onSelect: (id: string) => void;
    onNew: () => void;
};

export function RequestList({ requests, meId, selectedId, hasNewRequest, isChanged, onSelect, onNew }: Props) {
    // On a narrow panel the list is a menu that shows the request that is open.
    const [isMenuOpen, setIsMenuOpen] = useState(false);
    const selectedName = selectedId === NEW_REQUEST ? 'New request' : (requests.find((request) => request.id === selectedId)?.name ?? 'Requests');
    const choose = (action: () => void) => () => {
        setIsMenuOpen(false);
        action();
    };
    const row = (id: string, method: string, name: string, isUnsent: boolean, status: number | null = null) => (
        <button
            key={id}
            type="button"
            onClick={choose(() => onSelect(id))}
            aria-current={selectedId === id ? 'true' : undefined}
            data-testid={`api-request-item-${id}`}
            className={cn('flex w-full cursor-pointer items-center gap-2 rounded-chip px-2 py-1.5 text-left text-[12.5px] hover:bg-panel-2', selectedId === id ? 'bg-panel-2 font-medium text-body' : 'text-muted')}
        >
            <span className={cn('w-11 shrink-0 font-mono text-[10.5px] font-semibold', methodTone(method))}>{method}</span>
            <span className="min-w-0 flex-1 truncate">{name}</span>
            {isUnsent && <span role="img" aria-label="Changed, not sent" className="size-1.5 shrink-0 rounded-pill bg-accent" />}
            {status !== null && <span className={cn('shrink-0 font-mono text-[11px] font-medium', statusTone(status))}>{status}</span>}
        </button>
    );

    return (
        <>
            <button
                type="button"
                onClick={() => setIsMenuOpen((current) => !current)}
                aria-expanded={isMenuOpen}
                aria-controls="api-request-list"
                data-testid="api-request-menu"
                className="hidden w-full cursor-pointer items-center gap-2 border-b border-hair px-3 py-2 text-left text-[13px] font-medium text-body @max-[44rem]:flex"
            >
                <span className="min-w-0 flex-1 truncate">{selectedName}</span>
                <ChevronDown size={14} aria-hidden="true" className={cn('shrink-0 text-muted transition-transform', isMenuOpen && 'rotate-180')} />
            </button>
            <nav
                id="api-request-list"
                aria-label="Requests"
                className={cn('flex w-56 shrink-0 flex-col gap-3 overflow-y-auto border-r border-hair p-2 @max-[44rem]:w-full @max-[44rem]:border-r-0 @max-[44rem]:border-b', !isMenuOpen && '@max-[44rem]:hidden')}
                data-testid="api-request-list"
            >
                <button type="button" onClick={choose(onNew)} data-testid="api-new-request" className="flex cursor-pointer items-center justify-center gap-1.5 rounded-control border border-hair bg-app px-2 py-1.5 text-[12.5px] font-medium text-body hover:bg-panel-2">
                    <Plus size={13} aria-hidden="true" />
                    New request
                </button>
                {groupsOf(requests, meId).map((group) => (
                    <div key={group.id} data-testid={`api-request-group-${group.id}`} className="flex flex-col gap-0.5">
                        <div className="px-2 pb-1 text-[11.5px] font-medium text-muted">{group.label}</div>
                        {group.id === 'you' && hasNewRequest && row(NEW_REQUEST, 'GET', 'New request', false)}
                        {group.items.map((request) => row(request.id, request.method, request.name, isChanged(request.id), request.responses.find((response) => response.status !== null)?.status ?? null))}
                        {group.items.length === 0 && !(group.id === 'you' && hasNewRequest) && <p className="px-2 py-1 text-[12.5px] text-muted">None yet</p>}
                    </div>
                ))}
            </nav>
        </>
    );
}
