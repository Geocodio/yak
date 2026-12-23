import type { Page, PendingVisit } from '@inertiajs/core';
import { router } from '@inertiajs/react';
import { toast } from '@geocodio/console-ui';
import { useSyncExternalStore } from 'react';
import { DEFAULT_LOOK, changedParts, isSameChoice } from '@/look/look';
import { csrfToken } from '@/lib/csrfToken';
import { reportLook } from '@/lib/sentry';
import { reset, update } from '@/routes/settings/look';
import { isPanelFrameUrl } from '@/threads/dock/panelFrame';
import type { LookChoice, LookView } from '@/types/look';

/*
 * The look this tab shows. The server writes it into a full page load; from then on this module keeps the style block
 * and `data-theme` right. A look on trial lives here only, so a reload brings the saved one back.
 */

export type LookState = {
    /** The account's look as this tab knows it; null is the default. */
    saved: LookView | null;
    /** A look this tab tries, or one it is saving. */
    trial: LookView | null;
    /** What the bar says. */
    status: 'idle' | 'trying' | 'saving' | 'failed' | 'kept' | 'reset';
    /** A reason from the server for a failed save. */
    error: string | null;
    /** What the running save does, so the bar can name it and repeat it. */
    action: 'keep' | 'reset' | 'undo';
    /** The look before the last save. */
    previous: LookView | null;
};

const DARK_QUERY = '(prefers-color-scheme: dark)';
const NEWER_VERSION_STATUS = 409;
export const RESET_TEXT = 'Theme, font and light or dark are back to the start.';

let state: LookState = { saved: null, trial: null, status: 'idle', error: null, action: 'keep', previous: null };
/** In the frame of the side panel: the look of the page around it, which wins over the frame's own. */
let framed: LookView | undefined;
/** Only a look that this tab changed is newer than what a fresh frame draws itself. */
let hasSavedHere = false;
/** Saves run one after the other, so each one starts from what the one before it stored. */
let lastSave: Promise<unknown> = Promise.resolve();
/** Grows when a save starts and again when it ends, so a visit can tell whether one ran beside it. */
let saveMoments = 0;
let revision = 0;
let lastDrawn = '';
const listeners = new Set<() => void>();

/** The way out when a look breaks a page. */
function isClassicAddress(): boolean {
    return new URLSearchParams(window.location.search).get('look') === 'classic';
}

function shownLook(): LookView | null {
    if (framed !== undefined) {
        return framed;
    }

    return isClassicAddress() ? null : (state.trial ?? state.saved);
}

/** What the frame of the side panel must show; undefined when the look it loads itself is right. */
function lookForFrame(): LookView | undefined {
    if (isClassicAddress()) {
        return DEFAULT_LOOK;
    }

    return state.trial ?? (hasSavedHere ? (state.saved ?? DEFAULT_LOOK) : undefined);
}

function draw(): void {
    const look = shownLook();
    const root = document.documentElement;
    let style = document.getElementById('yak-look');

    if (look !== null && look.css !== '') {
        if (style === null) {
            style = document.createElement('style');
            style.id = 'yak-look';
            document.head.append(style);
        }
        if (style.textContent !== look.css) {
            style.textContent = look.css;
        }
    } else {
        style?.remove();
    }

    if (look?.side) {
        root.dataset.theme = look.side;
    } else {
        delete root.dataset.theme;
    }

    for (const meta of document.querySelectorAll<HTMLMetaElement>('meta[name="theme-color"]')) {
        meta.content = look?.themeColor ?? (meta.media.includes('dark') ? '#0f1011' : '#fbfbfc');
    }

    reportLook(look ?? DEFAULT_LOOK, state.trial !== null);
    const drawn = `${look?.css ?? ''}${look?.side ?? ''}`;
    if (drawn !== lastDrawn) {
        lastDrawn = drawn;
        revision++;
    }
    listeners.forEach((listener) => listener());
}

function set(next: Partial<LookState>): void {
    state = { ...state, ...next };
    draw();
}

/** Runs after every change of what shows: the look, or the computer's light or dark. */
export function onLookChange(listener: () => void): () => void {
    listeners.add(listener);
    const scheme = window.matchMedia(DARK_QUERY);
    scheme.addEventListener('change', listener);

    return () => {
        listeners.delete(listener);
        scheme.removeEventListener('change', listener);
    };
}

/** The side that shows, whatever the setting says. */
export function isDark(): boolean {
    const side = document.documentElement.dataset.theme;

    return side === undefined ? window.matchMedia(DARK_QUERY).matches : side === 'dark';
}

export function useIsDark(): boolean {
    return useSyncExternalStore(onLookChange, isDark, () => false);
}

/** A number that grows with each change of what shows, for what must read the colors again. */
export function useLookRevision(): string {
    return useSyncExternalStore(onLookChange, () => `${revision}:${isDark()}`, () => '');
}

export function useLookState(): LookState {
    return useSyncExternalStore(onLookChange, () => state);
}

export function tryLook(look: LookView): void {
    const isSaved = isSameChoice(look, state.saved ?? DEFAULT_LOOK);
    set({ trial: isSaved ? null : look, status: isSaved ? 'idle' : 'trying', error: null, action: 'keep' });
}

export function goBack(): void {
    set({ trial: null, status: 'idle', error: null });
}

type Saved = { look: LookView; previous: LookView };

/** Runs a save after the ones before it, also when one of them failed. */
function afterOtherSaves<Result>(run: () => Promise<Result>): Promise<Result> {
    const save = lastSave.then(run);
    lastSave = save.catch(() => undefined);

    return save;
}

async function request(change: Partial<LookChoice> | null): Promise<Saved> {
    saveMoments++;
    try {
        return await send(change);
    } finally {
        saveMoments++;
    }
}

async function send(change: Partial<LookChoice> | null): Promise<Saved> {
    const response = await fetch(change === null ? reset.url() : update.url(), {
        method: change === null ? 'DELETE' : 'PATCH',
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-XSRF-TOKEN': csrfToken() },
        body: change === null ? undefined : JSON.stringify(change),
    });
    const body = (await response.json().catch(() => null)) as (Saved & { message?: string }) | null;

    if (!response.ok || body?.look === undefined) {
        throw new Error(response.status === NEWER_VERSION_STATUS ? body?.message : undefined);
    }

    hasSavedHere = true;
    // A page fetched ahead of a click still carries the old look.
    router.flushAll();

    return body;
}

/**
 * Shows `target` at once, saves it, and says so in the bar. Only a reset clears the whole look: any other save sends the
 * parts that changed, so a part that another device changed meanwhile survives.
 */
async function save(target: LookView, action: LookState['action']): Promise<void> {
    set({ trial: target, status: 'saving', error: null, action });

    try {
        const { look, previous } = await afterOtherSaves(() => request(action === 'reset' ? null : changedParts(state.saved ?? DEFAULT_LOOK, target)));
        set({ saved: look, trial: null, status: action === 'keep' ? 'kept' : action === 'reset' ? 'reset' : 'idle', previous });
    } catch (error) {
        set({ status: 'failed', error: (error as Error).message || null });
    }
}

export const keepLook = (): void => void (state.trial && save(state.trial, 'keep'));
export const resetLook = (): void => void save(DEFAULT_LOOK, 'reset');
export const undoLook = (): void => void (state.previous && save(state.previous, 'undo'));
export const retrySave = (): void => void (state.trial && save(state.trial, state.action));

/** A save from the command palette: it applies with the server's answer and offers Undo in a toast. */
async function saveFromPalette(change: Partial<LookChoice> | null, message: string | null): Promise<void> {
    try {
        const { look, previous } = await afterOtherSaves(() => request(change));
        // A look that the bar is saving now comes after this one and stays on screen.
        set({ saved: look, ...(state.status === 'saving' ? {} : { trial: null, status: 'idle' as const, error: null }) });
        if (message !== null) {
            toast.success(message, { action: { label: 'Undo', onClick: () => void saveFromPalette(changedParts(look, previous), null) } });
        }
    } catch (error) {
        toast.error((error as Error).message || 'Yak could not save your look.');
    }
}

export const pickTheme = (theme: string, label: string): void => void saveFromPalette({ theme }, `${label} is your theme now.`);
export const resetFromPalette = (): void => void saveFromPalette(null, RESET_TEXT);

/**
 * Keeps the frame of the side panel in the look of the page around it, also while it is on trial. The frame asks for it
 * when it starts to listen, because a message sent before that is lost.
 */
export function shareLookWith(frame: () => Window | null | undefined): () => void {
    const share = () => frame()?.postMessage({ source: 'yak-look', look: lookForFrame() }, window.location.origin);
    const onMessage = (event: MessageEvent) => {
        if (event.source === frame() && event.origin === window.location.origin && event.data?.source === 'yak-look-wanted') {
            share();
        }
    };
    window.addEventListener('message', onMessage);
    const stopFollowing = onLookChange(share);

    return () => {
        window.removeEventListener('message', onMessage);
        stopFollowing();
    };
}

/** The look a server page carries: the settings page has the stored one, also under `?look=classic`. */
function lookOfPage(page: Page): LookView | null {
    const props = page.props as { look?: LookView; saved?: LookView };

    return (page.component === 'Settings/Look' ? props.saved : props.look) ?? null;
}

/** Called once, before the first page draws. */
export function startLook(initialPage: Page): void {
    state = { ...state, saved: lookOfPage(initialPage) };
    draw();

    // Only a whole page carries the look: a partial reload keeps what the page had before, which may be old by now.
    // So may the look of a page that the server made before or beside a save.
    const visits = new Map<string, { isPartial: boolean; address: string; saveMoment?: number }>();
    /** The save moment of each page loaded ahead of its click, by address: such a page has no start of its own. */
    const loadedAhead = new Map<string, number>();
    const remember = ({ id, only, except, url }: PendingVisit, saveMoment?: number) => {
        visits.set(id, { isPartial: only.length > 0 || except.length > 0, address: url.pathname + url.search, saveMoment });
    };
    router.on('before', (event) => remember(event.detail.visit));
    router.on('start', (event) => remember(event.detail.visit, saveMoments));
    // On arrival, not at the start: a click may still use the page before a refresh of it that is under way.
    router.on('prefetched', (event) => {
        const { address, saveMoment } = visits.get(event.detail.visit.id) ?? {};
        if (address !== undefined && saveMoment !== undefined) {
            loadedAhead.set(address, saveMoment);
        }
    });
    router.on('finish', (event) => void visits.delete(event.detail.visit.id));
    router.on('success', (event) => {
        const visitId = event.detail.visitId ?? '';
        const visit = visits.get(visitId);
        visits.delete(visitId);
        const saveMoment = visit?.saveMoment ?? loadedAhead.get(visit?.address ?? '') ?? 0;
        if (visit?.isPartial || saveMoment !== saveMoments) {
            return;
        }
        set({ saved: lookOfPage(event.detail.page) });
    });
    // Another page, also by back and forward, which may arrive on an address with `?look=classic` or leave one. A page
    // that only reads itself again does not come here, so the bar keeps its Undo while a thread is live.
    router.on('navigate', () => set(state.status === 'kept' || state.status === 'reset' ? { status: 'idle' } : {}));

    if (window.parent !== window && isPanelFrameUrl(window.location.href)) {
        window.addEventListener('message', (event) => {
            if (event.source === window.parent && event.origin === window.location.origin && event.data?.source === 'yak-look') {
                framed = event.data.look;
                draw();
            }
        });
        window.parent.postMessage({ source: 'yak-look-wanted' }, window.location.origin);
    }
}
