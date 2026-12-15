import { router } from '@inertiajs/react';
import { toast } from '@geocodio/console-ui';
import { runNow, toggle, update } from '@/routes/automations';
import { update as updateBuiltInRoute } from '@/routes/automations/built-in';

/** First message of a validation bag, or a general sentence. */
export function firstError(errors: Record<string, string>): string {
    return Object.values(errors)[0] ?? 'Something went wrong. Try again.';
}

type Done = () => void;

/** `revision` is of the card the person looked at: the server refuses to turn on what changed since. */
export function switchAutomation(id: string, on: boolean, extra: { revision?: string; allowedWrites?: string[] } = {}, done?: Done): void {
    router.post(toggle.url(id), { on, ...extra }, {
        preserveScroll: true,
        preserveState: true,
        onError: (errors) => toast.error(firstError(errors)),
        onFinish: done,
    });
}

export function tryNow(id: string, revision: string, done?: Done): void {
    router.post(runNow.url(id), { revision }, {
        preserveScroll: true,
        preserveState: true,
        onError: (errors) => toast.error(firstError(errors)),
        onFinish: done,
    });
}

/** Saves some fields of an automation without opening the dialog. */
export function patchAutomation(id: string, data: Record<string, unknown>, done?: Done): void {
    router.patch(update.url(id), data as Record<string, never>, {
        preserveScroll: true,
        preserveState: true,
        onError: (errors) => toast.error(firstError(errors)),
        onFinish: done,
    });
}

/** Switches a built-in job, or saves the repositories it stays out of. */
export function updateBuiltIn(id: string, data: { on?: boolean; excludedRepositories?: string[] }, callbacks: { onSuccess?: Done; onFinish?: Done } = {}): void {
    router.patch(updateBuiltInRoute.url(id), data, {
        preserveScroll: true,
        preserveState: true,
        onError: (errors) => toast.error(firstError(errors)),
        ...callbacks,
    });
}
