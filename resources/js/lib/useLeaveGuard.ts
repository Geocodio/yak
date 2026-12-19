import type { PendingVisit, VisitCallbacks } from '@inertiajs/core';
import { router } from '@inertiajs/react';
import { createElement, useEffect, useState, type ReactNode } from 'react';
import { ConfirmDialog } from '@geocodio/console-ui';

// Shared by every guard on the page: one answer is enough when several sections have changes.
let isVisitConfirmed = false;
let hasLeft = false;

/**
 * While `isDirty`, asks before a GET visit to another page and before the tab
 * closes. Saves (non-GET), prefetches and reloads of the current page pass
 * through. A confirmed visit is issued again with every option it had.
 *
 * Browser back and forward are not guarded: Inertia handles `popstate` without
 * firing `before`, so only link clicks and `router.visit` calls reach the dialog.
 * The tab close prompt still covers leaving the site.
 */
export function useLeaveGuard(isDirty: boolean): { dialog: ReactNode } {
    const [pending, setPending] = useState<(PendingVisit & Partial<VisitCallbacks>) | null>(null);

    useEffect(() => {
        hasLeft = false;

        if (!isDirty) {
            return;
        }

        const removeBefore = router.on('before', (event) => {
            const { visit } = event.detail;

            if (isVisitConfirmed || event.defaultPrevented || visit.prefetch || visit.method !== 'get' || visit.url.pathname === window.location.pathname) {
                return;
            }

            setPending(visit);

            return false;
        });
        // A confirmed visit to a new version of Yak loads the whole page, which must not ask again. The Mac app would block it.
        const warnBeforeUnload = (event: BeforeUnloadEvent) => {
            if (!hasLeft) {
                event.preventDefault();
            }
        };
        window.addEventListener('beforeunload', warnBeforeUnload);

        return () => {
            removeBefore();
            window.removeEventListener('beforeunload', warnBeforeUnload);
        };
    }, [isDirty]);

    const leave = () => {
        if (pending === null) {
            return;
        }

        // `before` fires synchronously inside `visit`, so the flag only covers this one visit.
        isVisitConfirmed = true;
        // Only a full page load may pass `beforeunload`. A visit that fails leaves the draft here, and still guarded.
        const stopWatching = router.on('location', () => {
            hasLeft = true;
        });

        try {
            router.visit(pending.url, {
                ...pending,
                onFinish: (visit) => {
                    stopWatching();
                    pending.onFinish?.(visit);
                },
            });
        } finally {
            isVisitConfirmed = false;
        }

        setPending(null);
    };

    const dialog = createElement(ConfirmDialog, {
        open: pending !== null,
        onOpenChange: (open: boolean) => !open && setPending(null),
        title: 'Leave without saving?',
        body: 'This section has changes that are not saved. They are lost if you leave.',
        confirmLabel: 'Leave',
        destructive: true,
        confirmTestId: 'leave-guard-confirm',
        onConfirm: leave,
    });

    return { dialog };
}
