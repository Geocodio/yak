import { useState } from 'react';
import { toggled } from '@/components/viewMenu/menuSpec';
import { csrfToken } from '@/lib/csrfToken';
import { readTicketView, type TicketView } from '@/lib/linearTicketView';
import { update } from '@/routes/settings/linear-ticket-list';

/** The view of the tickets: the account's until the person changes it here, then theirs at once while the save goes out. */
export function useTicketView(saved: Record<string, unknown>) {
    const [picked, setPicked] = useState<Partial<TicketView>>({});
    const view = readTicketView({ ...saved, ...picked });
    const change = (patch: Partial<TicketView>) => {
        setPicked({ ...picked, ...patch });
        void fetch(update.url(), {
            method: 'PATCH',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-XSRF-TOKEN': csrfToken() },
            body: JSON.stringify(patch),
        }).catch(() => {
            // Offline: the choice holds for this page view, and the next one tries again.
        });
    };

    return { view, change, toggleGroup: (key: string) => change({ collapsed: toggled(view.collapsed, key) }) };
}
