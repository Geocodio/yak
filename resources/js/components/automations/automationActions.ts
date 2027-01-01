import { router } from '@inertiajs/react';
import { toast } from '@geocodio/console-ui';
import { runNow, toggle, update } from '@/routes/automations';
import { dismiss, turnOn } from '@/routes/automations/proposal';
import { update as updateBuiltInRoute } from '@/routes/automations/built-in';
import { updateSentryPolicy } from '@/actions/App/Http/Controllers/Automations/BuiltInAutomationController';
import type { SentryPolicyValues } from '@/types/automations';
import type { SharedProps } from '@/types/shared';
import { homeZone } from './schedule';

/** First message of a validation bag, or a general sentence. */
export function firstError(errors: Record<string, string>): string {
    return Object.values(errors)[0] ?? 'Something went wrong. Try again.';
}

type Done = () => void;

/** What a card does with the answer to "Turn on". */
export type TurnOnCallbacks = { onDone: Done; onFailed: (message: string) => void; /** The secret address of a call automation, sent once. */ onCallUrl: (url: string) => void };

// Returns nothing from the failure handlers, so the global ones still run: they reload an ended session.
const turnOnVisit = ({ onDone, onFailed, onCallUrl }: TurnOnCallbacks) => ({
    preserveScroll: true,
    preserveState: true,
    onSuccess: (page: { props: object }) => {
        const { callUrl } = (page.props as SharedProps).flash;

        if (callUrl != null) {
            onCallUrl(callUrl);
        }
    },
    onError: (errors: Record<string, string>) => onFailed(firstError(errors)),
    onHttpException: () => onFailed('Yak could not turn it on. Try again.'),
    onNetworkError: () => onFailed('You are offline. Try again when the connection is back.'),
    onFinish: onDone,
});

/**
 * Turns on the automation of a card in a thread. One that a setup run drew goes to its own address: the server checks it again against what the person may use now.
 * `revision` is of the card the person looked at: the server refuses to turn on what changed since. The time zone counts only for an automation that names none.
 */
export function turnOnFromCard(card: { id: string; hasProposal: boolean }, extra: { revision: string; allowedWrites: string[]; isPrivate?: boolean }, callbacks: TurnOnCallbacks): void {
    const data = { ...extra, timezone: homeZone() };

    if (card.hasProposal) {
        router.post(turnOn.url(card.id), data, turnOnVisit(callbacks));
    } else {
        router.post(toggle.url(card.id), { on: true, ...data }, turnOnVisit(callbacks));
    }
}

/** Deletes a draft that a thread proposed, unless it changed since the person looked at it. The card leaves the page with the answer. */
export function dismissProposal(id: string, revision: string, { onDone, onFailed }: Pick<TurnOnCallbacks, 'onDone' | 'onFailed'>): void {
    router.delete(dismiss.url(id), {
        data: { revision },
        preserveScroll: true,
        preserveState: true,
        onError: (errors) => onFailed(firstError(errors)),
        onHttpException: () => onFailed('Yak could not dismiss it. Try again.'),
        onNetworkError: () => onFailed('You are offline. Try again when the connection is back.'),
        onFinish: onDone,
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

/** Saves the Sentry policy of the built-in job. All five fields go together. */
export function saveSentryPolicy(values: SentryPolicyValues, callbacks: { onFinish?: Done } = {}): void {
    router.put(updateSentryPolicy.url(), values, {
        preserveScroll: true,
        preserveState: true,
        onError: (errors) => toast.error(firstError(errors)),
        ...callbacks,
    });
}
