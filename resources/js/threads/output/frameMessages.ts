/** A box in the framed document's own coordinates. */
export type FrameRect = { x: number; y: number; width: number; height: number };

/** What the frame's script knows about an element. `path` is its nth-of-type path from body, which also finds it in Claude's own file. */
export type FrameAnchor = { id: string | null; selector: string; tag: string; text: string; path?: string | null };

export type FrameMessage =
    | { type: 'yak.notes.ready'; version: 1 }
    | { type: 'yak.notes.pick'; anchor: FrameAnchor; rect: FrameRect }
    | { type: 'yak.notes.hover'; rect: FrameRect | null }
    | { type: 'yak.notes.rects'; items: { key: string; rect: FrameRect | null }[] }
    | { type: 'yak.notes.scroll'; x: number; y: number; maxY: number | null; pageHeight: number | null }
    | { type: 'yak.notes.pointer'; anchor: FrameAnchor | null; x: number; y: number; mode: 'point' | 'note' }
    | { type: 'yak.notes.key'; key: 'n' | 'Escape' }
    /** A key that the page itself has no use for, so the viewer around it can turn to the next page or close. */
    | { type: 'yak.notes.turn'; key: 'ArrowLeft' | 'ArrowRight' | 'Escape' }
    | { type: 'yak.notes.typing'; on: boolean }
    | { type: 'yak.notes.location'; path: string }
    | { type: 'yak.notes.empty'; on: boolean; error: string | null }
    /** The answer to one step of a review case, or to its texts. `error` says what the page does not have. */
    | { type: 'yak.notes.case'; id: number; error: string | null }
    /** Sent by the preview proxy's own page, shown while the app does not answer. `on` is false when it makes way for the app. */
    | { type: 'yak.preview.unreachable'; on: boolean };

const MAX_SELECTOR = 1024;
const MAX_TEXT = 200;
const MAX_ERROR = 300;
const MAX_ITEMS = 500;
const TAG = /^[a-z][a-z0-9-]{0,31}$/;
const MAX_PATH = 1024;
const YAK_ID = /^[A-Za-z0-9_-]{1,64}$/;

/** One rule for a page path, the same as the server's: one leading slash, no `//` or backslash second character, at most 1024 characters, no control characters. */
export function isSafePreviewPath(path: string): boolean {
    // eslint-disable-next-line no-control-regex
    return path.length <= MAX_PATH && /^\/(?![/\\])/.test(path) && !/[\u0000-\u001F\u007F]/.test(path);
}

/** True when a message came from this frame's own window and, when the preview's origin is known, from that origin. */
export function acceptsFrameMessage(event: { source: unknown; origin: string }, frameWindow: unknown, origin: string | null): boolean {
    return frameWindow !== null && event.source === frameWindow && (origin === null || event.origin === origin);
}

function isRecord(value: unknown): value is Record<string, unknown> {
    return typeof value === 'object' && value !== null && !Array.isArray(value);
}

function readRect(value: unknown): FrameRect | null {
    if (!isRecord(value)) {
        return null;
    }

    const { x, y, width, height } = value;

    return [x, y, width, height].every((number) => typeof number === 'number' && Number.isFinite(number)) ? { x: x as number, y: y as number, width: width as number, height: height as number } : null;
}

export function readAnchor(value: unknown): FrameAnchor | null {
    if (!isRecord(value)) {
        return null;
    }

    const { id, selector, tag, text, path } = value;

    if (typeof selector !== 'string' || selector === '' || selector.length > MAX_SELECTOR || typeof text !== 'string' || text.length > MAX_TEXT || typeof tag !== 'string' || !TAG.test(tag)) {
        return null;
    }

    if (id !== null && (typeof id !== 'string' || !YAK_ID.test(id))) {
        return null;
    }

    return { id, selector, tag, text, path: typeof path === 'string' && path !== '' && path.length <= MAX_SELECTOR ? path : null };
}

/** A length in pixels, or null when the page runs an older script or sends something else. */
function readLength(value: unknown): number | null {
    return typeof value === 'number' && Number.isFinite(value) && value >= 0 ? value : null;
}

/** The page's own error text on one line, without control or invisible characters, so that a person sees all of what a message to Yak quotes. */
function readError(value: unknown): string | null {
    const text = typeof value === 'string' ? value.slice(0, MAX_ERROR).replace(/[\s\p{C}\p{Default_Ignorable_Code_Point}]+/gu, ' ').trim() : '';

    return text === '' ? null : text;
}

/** A message from the frame, or null when it is not one of ours or breaks a cap. The file inside the frame can post anything. */
export function readFrameMessage(data: unknown): FrameMessage | null {
    if (!isRecord(data) || typeof data.type !== 'string') {
        return null;
    }

    switch (data.type) {
        case 'yak.notes.ready':
            return { type: data.type, version: 1 };
        case 'yak.notes.pick': {
            const anchor = readAnchor(data.anchor);
            const rect = readRect(data.rect);

            return anchor === null || rect === null ? null : { type: data.type, anchor, rect };
        }
        case 'yak.notes.hover': {
            if (data.rect === null) {
                return { type: data.type, rect: null };
            }
            const rect = readRect(data.rect);

            return rect === null ? null : { type: data.type, rect };
        }
        case 'yak.notes.rects': {
            if (!Array.isArray(data.items) || data.items.length > MAX_ITEMS) {
                return null;
            }

            const items: { key: string; rect: FrameRect | null }[] = [];

            for (const item of data.items) {
                if (!isRecord(item) || typeof item.key !== 'string' || item.key.length > 64) {
                    return null;
                }
                const rect = item.rect === null ? null : readRect(item.rect);

                if (item.rect !== null && rect === null) {
                    return null;
                }
                items.push({ key: item.key, rect });
            }

            return { type: data.type, items };
        }
        case 'yak.notes.scroll':
            if (typeof data.x !== 'number' || !Number.isFinite(data.x) || typeof data.y !== 'number' || !Number.isFinite(data.y)) {
                return null;
            }

            return { type: data.type, x: data.x, y: data.y, maxY: readLength(data.maxY), pageHeight: readLength(data.pageHeight) };
        case 'yak.notes.pointer': {
            const { x, y, mode } = data;

            if ((mode !== 'point' && mode !== 'note') || data.anchor === undefined) {
                return null;
            }

            if (data.anchor === null) {
                return { type: data.type, anchor: null, x: 0, y: 0, mode };
            }

            const anchor = readAnchor(data.anchor);
            const isFraction = (value: unknown): value is number => typeof value === 'number' && Number.isFinite(value) && value >= 0 && value <= 1;

            return anchor === null || !isFraction(x) || !isFraction(y) ? null : { type: data.type, anchor, x, y, mode };
        }
        case 'yak.notes.key':
            return data.key === 'n' || data.key === 'Escape' ? { type: data.type, key: data.key } : null;
        case 'yak.notes.turn':
            return data.key === 'ArrowLeft' || data.key === 'ArrowRight' || data.key === 'Escape' ? { type: data.type, key: data.key } : null;
        case 'yak.notes.typing':
            return typeof data.on === 'boolean' ? { type: data.type, on: data.on } : null;
        case 'yak.notes.location':
            return typeof data.path === 'string' && isSafePreviewPath(data.path) ? { type: data.type, path: data.path } : null;
        case 'yak.notes.empty':
            return typeof data.on === 'boolean' ? { type: data.type, on: data.on, error: readError(data.error) } : null;
        case 'yak.notes.case':
            return typeof data.id === 'number' && Number.isFinite(data.id) && (data.error === null || typeof data.error === 'string') ? { type: data.type, id: data.id, error: readError(data.error) } : null;
        case 'yak.preview.unreachable':
            return typeof data.on === 'boolean' ? { type: data.type, on: data.on } : null;
        default:
            return null;
    }
}

/** Where a document rectangle's top left sits in the frame's viewport. */
export function pagePosition(rect: FrameRect, scroll: { x: number; y: number }): { left: number; top: number } {
    return { left: rect.x - scroll.x, top: rect.y - scroll.y };
}
