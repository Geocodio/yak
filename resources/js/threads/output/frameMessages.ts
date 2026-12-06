/** A box in the framed document's own coordinates. */
export type FrameRect = { x: number; y: number; width: number; height: number };

/** What the frame's script knows about an element. `path` is its nth-of-type path from body, which also finds it in Claude's own file. */
export type FrameAnchor = { id: string | null; selector: string; tag: string; text: string; path?: string | null };

export type FrameMessage =
    | { type: 'yak.notes.ready'; version: 1 }
    | { type: 'yak.notes.pick'; anchor: FrameAnchor; rect: FrameRect }
    | { type: 'yak.notes.hover'; rect: FrameRect | null }
    | { type: 'yak.notes.rects'; items: { key: string; rect: FrameRect | null }[] }
    | { type: 'yak.notes.scroll'; x: number; y: number }
    | { type: 'yak.notes.key'; key: 'n' | 'Escape' };

const MAX_SELECTOR = 1024;
const MAX_TEXT = 200;
const MAX_ITEMS = 500;
const TAG = /^[a-z][a-z0-9-]{0,31}$/;
const YAK_ID = /^[A-Za-z0-9_-]{1,64}$/;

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
            return typeof data.x === 'number' && Number.isFinite(data.x) && typeof data.y === 'number' && Number.isFinite(data.y) ? { type: data.type, x: data.x, y: data.y } : null;
        case 'yak.notes.key':
            return data.key === 'n' || data.key === 'Escape' ? { type: data.type, key: data.key } : null;
        default:
            return null;
    }
}

/** Where a document rectangle's top left sits in the frame's viewport. */
export function pagePosition(rect: FrameRect, scroll: { x: number; y: number }): { left: number; top: number } {
    return { left: rect.x - scroll.x, top: rect.y - scroll.y };
}
