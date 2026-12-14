import type { PersonRef } from '../../types/people.ts';
import { readAnchor, type FrameAnchor } from '../output/frameMessages.ts';
import { othersOf } from './people.ts';

export const CURSOR_EVERY_MS = 66;
export const CURSOR_IDLE_MS = 3000;
export const CURSOR_GONE_MS = 60000;
export const DRAFT_EVERY_MS = 250;
export const SCROLL_EVERY_MS = 250;
/** Counted in characters (code points), so four-byte characters count once. */
export const DRAFT_TEXT_MAX = 1000;

const MAX_PATH = 1024;
const APP = /^[a-z0-9]+(-[a-z0-9]+)*$/;
const TARGET = /^(app|(file|thread):[A-Za-z0-9_-]{1,64}|code:[^\n]{1,1024})$/;

/**
 * An output a person has open: a target id and, where one target has several views, which view. `app` names the app of a
 * preview with several; absent or null is the default app, which is also what a client that sends none means.
 */
export type Spot = { target: string; path: string | null; app?: string | null };

export type DraftAnchor = { kind: 'element'; element: FrameAnchor } | { kind: 'lines'; repo: string; path: string; side: 'old' | 'new' | 'file'; startLine: number; endLine: number };

export type WherePayload = { target: string | null; path: string | null; app?: string; scrollY: number | null };
export type CursorPayload = { target: string; path: string | null; app?: string; anchor: FrameAnchor | null; x: number; y: number; mode: 'point' | 'note' };
export type NoteDraftPayload = { target: string; path: string | null; app?: string; anchor: DraftAnchor; text: string | null };

export type LiveState = {
    where: Record<number, { spot: Spot | null; scrollY: number | null; at: number }>;
    cursors: Record<number, { spot: Spot; anchor: FrameAnchor; x: number; y: number; mode: 'point' | 'note'; at: number }>;
    drafts: Record<number, { spot: Spot; anchor: DraftAnchor; text: string; at: number }>;
};

export const EMPTY_LIVE_STATE: LiveState = { where: {}, cursors: {}, drafts: {} };

export function isSameSpot(a: Spot | null, b: Spot | null): boolean {
    return a !== null && b !== null && a.target === b.target && a.path === b.path && (a.app ?? null) === (b.app ?? null);
}

function isRecord(value: unknown): value is Record<string, unknown> {
    return typeof value === 'object' && value !== null && !Array.isArray(value);
}

function isFraction(value: unknown): value is number {
    return typeof value === 'number' && Number.isFinite(value) && value >= 0 && value <= 1;
}

function isTarget(value: unknown): value is string {
    return typeof value === 'string' && TARGET.test(value);
}

/** `undefined` when the value is not a valid path. */
function readPath(value: unknown): string | null | undefined {
    if (value === null) {
        return null;
    }

    // eslint-disable-next-line no-control-regex
    return typeof value === 'string' && value.length <= MAX_PATH && !/[\u0000-\u001F\u007F]/.test(value) ? value : undefined;
}

/** Absent is the default app; `undefined` when the value is not a valid app name. */
function readApp(value: unknown): string | null | undefined {
    if (value === undefined || value === null) {
        return null;
    }

    return typeof value === 'string' && value.length <= 20 && APP.test(value) ? value : undefined;
}

/** The wire and state shape of an app: the key is left out for the default app, so a spot of one app looks the same as before apps existed. */
export function appKey(app: string | null | undefined): { app?: string } {
    return app ? { app } : {};
}

function isLine(value: unknown): value is number {
    return typeof value === 'number' && Number.isInteger(value) && value >= 1 && value <= 10_000_000;
}

function readDraftAnchor(value: unknown): DraftAnchor | null {
    if (!isRecord(value)) {
        return null;
    }

    if (value.kind === 'element') {
        const element = readAnchor(value.element);

        return element === null ? null : { kind: 'element', element };
    }

    if (value.kind === 'lines') {
        const { repo, path, side, startLine, endLine } = value;

        if (typeof repo !== 'string' || repo === '' || repo.length > MAX_PATH || typeof path !== 'string' || path === '' || path.length > MAX_PATH) {
            return null;
        }

        if ((side !== 'old' && side !== 'new' && side !== 'file') || !isLine(startLine) || !isLine(endLine)) {
            return null;
        }

        return { kind: 'lines', repo, path, side, startLine, endLine };
    }

    return null;
}

/** Keeps only the listed keys; who sent it comes from the socket, never from the payload. */
export function readWherePayload(payload: unknown): WherePayload | null {
    if (!isRecord(payload)) {
        return null;
    }

    const { target, scrollY } = payload;
    const path = readPath(payload.path);
    const app = readApp(payload.app);

    if (path === undefined || app === undefined || (target !== null && !isTarget(target)) || (scrollY !== null && !isFraction(scrollY))) {
        return null;
    }

    return { target, path, ...appKey(app), scrollY };
}

export function readCursorPayload(payload: unknown): CursorPayload | null {
    if (!isRecord(payload)) {
        return null;
    }

    const { target, x, y, mode } = payload;
    const path = readPath(payload.path);
    const app = readApp(payload.app);

    if (!isTarget(target) || path === undefined || app === undefined || (mode !== 'point' && mode !== 'note')) {
        return null;
    }

    if (payload.anchor === null) {
        return { target, path, ...appKey(app), anchor: null, x: 0, y: 0, mode };
    }

    const anchor = readAnchor(payload.anchor);

    return anchor === null || !isFraction(x) || !isFraction(y) ? null : { target, path, ...appKey(app), anchor, x, y, mode };
}

export function readNoteDraftPayload(payload: unknown): NoteDraftPayload | null {
    if (!isRecord(payload)) {
        return null;
    }

    const { target, text } = payload;
    const path = readPath(payload.path);
    const app = readApp(payload.app);
    const anchor = readDraftAnchor(payload.anchor);

    if (!isTarget(target) || path === undefined || app === undefined || anchor === null) {
        return null;
    }

    if (text !== null && (typeof text !== 'string' || Array.from(text).length > DRAFT_TEXT_MAX)) {
        return null;
    }

    return { target, path, ...appKey(app), anchor, text };
}

export function applyWhere(state: LiveState, senderId: number, payload: WherePayload, now: number): LiveState {
    const spot = payload.target === null ? null : { target: payload.target, path: payload.path, ...appKey(payload.app) };
    const earlier = state.where[senderId];
    // Moving within the same spot (a scroll) keeps the time the person arrived, which orders the join chip.
    const isStaying = earlier !== undefined && isSameSpot(earlier.spot, spot);
    const at = isStaying ? earlier.at : now;
    const where = { ...state.where, [senderId]: { spot, scrollY: payload.scrollY, at } };

    if (isStaying) {
        return { ...state, where };
    }

    // A person who moves leaves their pointer and draft behind: drop both, so neither comes back with them.
    const { [senderId]: _cursor, ...cursors } = state.cursors;
    const { [senderId]: _draft, ...drafts } = state.drafts;

    return { where, cursors, drafts };
}

export function applyCursor(state: LiveState, senderId: number, payload: CursorPayload, now: number): LiveState {
    if (payload.anchor === null) {
        const { [senderId]: _removed, ...rest } = state.cursors;

        return { ...state, cursors: rest };
    }

    const entry = { spot: { target: payload.target, path: payload.path, ...appKey(payload.app) }, anchor: payload.anchor, x: payload.x, y: payload.y, mode: payload.mode, at: now };

    return { ...state, cursors: { ...state.cursors, [senderId]: entry } };
}

export function applyNoteDraft(state: LiveState, senderId: number, payload: NoteDraftPayload, now: number): LiveState {
    if (payload.text === null) {
        const { [senderId]: _removed, ...rest } = state.drafts;

        return { ...state, drafts: rest };
    }

    const entry = { spot: { target: payload.target, path: payload.path, ...appKey(payload.app) }, anchor: payload.anchor, text: payload.text, at: now };

    return { ...state, drafts: { ...state.drafts, [senderId]: entry } };
}

/** Drops every entry of a sender who is not in the list. */
export function forgetPeople(state: LiveState, presentIds: number[]): LiveState {
    const keep = new Set(presentIds);
    const only = <T>(entries: Record<number, T>): Record<number, T> => Object.fromEntries(Object.entries(entries).filter(([id]) => keep.has(Number(id)))) as Record<number, T>;

    return { where: only(state.where), cursors: only(state.cursors), drafts: only(state.drafts) };
}

export function spotOf(state: LiveState, personId: number): Spot | null {
    return state.where[personId]?.spot ?? null;
}

/** Present others who are at the spot now, in join order. */
export function peopleAt(state: LiveState, members: PersonRef[], myId: number | null, spot: Spot | null): PersonRef[] {
    return othersOf(members, myId).filter((person) => isSameSpot(spotOf(state, person.id as number), spot));
}

export function cursorsAt(state: LiveState, members: PersonRef[], myId: number | null, spot: Spot | null, now: number): { person: PersonRef; anchor: FrameAnchor; x: number; y: number; mode: 'point' | 'note'; isIdle: boolean }[] {
    return peopleAt(state, members, myId, spot).flatMap((person) => {
        const entry = state.cursors[person.id as number];

        if (entry === undefined || !isSameSpot(entry.spot, spot) || now - entry.at > CURSOR_GONE_MS) {
            return [];
        }

        return [{ person, anchor: entry.anchor, x: entry.x, y: entry.y, mode: entry.mode, isIdle: now - entry.at > CURSOR_IDLE_MS }];
    });
}

export function draftsAt(state: LiveState, members: PersonRef[], myId: number | null, spot: Spot | null): { person: PersonRef; anchor: DraftAnchor; text: string }[] {
    return peopleAt(state, members, myId, spot).flatMap((person) => {
        const entry = state.drafts[person.id as number];

        return entry === undefined || !isSameSpot(entry.spot, spot) ? [] : [{ person, anchor: entry.anchor, text: entry.text }];
    });
}

/** The target other than mine that most teammates have open; ties go to the one opened first. */
export function joinChipOf(state: LiveState, members: PersonRef[], myId: number | null, mySpot: Spot | null): { target: string; people: PersonRef[] } | null {
    const groups = new Map<string, { people: PersonRef[]; firstAt: number }>();

    for (const person of othersOf(members, myId)) {
        const entry = state.where[person.id as number];

        if (entry === undefined || entry.spot === null || entry.spot.target === mySpot?.target) {
            continue;
        }

        const group = groups.get(entry.spot.target) ?? { people: [], firstAt: entry.at };
        group.people.push(person);
        group.firstAt = Math.min(group.firstAt, entry.at);
        groups.set(entry.spot.target, group);
    }

    let best: { target: string; people: PersonRef[]; firstAt: number } | null = null;

    for (const [target, group] of groups) {
        if (best === null || group.people.length > best.people.length || (group.people.length === best.people.length && group.firstAt < best.firstAt)) {
            best = { target, ...group };
        }
    }

    return best === null ? null : { target: best.target, people: best.people };
}

/** `gone` when the person is not present or has no output open; null when nothing is known yet. */
export function followedSpot(state: LiveState, members: PersonRef[], personId: number): { spot: Spot; scrollY: number | null } | 'gone' | null {
    if (!members.some((member) => member.id === personId)) {
        return 'gone';
    }

    const entry = state.where[personId];

    if (entry === undefined) {
        return null;
    }

    return entry.spot === null ? 'gone' : { spot: entry.spot, scrollY: entry.scrollY };
}
