import type { PersonRef } from '@/types/people';
import type { SharedFile } from '@/types/threads';

const KIND_LABELS: Record<SharedFile['kind'], string> = { report: 'Report', image: 'Image', video: 'Video', csv: 'CSV', pdf: 'PDF', text: 'Text', file: 'File' };

export function kindLabel(file: SharedFile): string {
    return KIND_LABELS[file.kind];
}

const VIEWABLE_KINDS = ['image', 'video', 'pdf', 'text'] as const;

/** Whether the lightbox can show the file in place: an image, a video, a PDF or a text file. */
export function isViewable(kind: SharedFile['kind']): kind is (typeof VIEWABLE_KINDS)[number] {
    return (VIEWABLE_KINDS as readonly string[]).includes(kind);
}

/** Open for an HTML report (the viewer), View for what the lightbox shows (with a download beside it), Download for the rest. */
export function openAction(file: Pick<SharedFile, 'kind'>): 'open' | 'view' | 'download' {
    return file.kind === 'report' ? 'open' : isViewable(file.kind) ? 'view' : 'download';
}

/** The link a person copies: the Yak page for the file, on this host. */
export function fileLink(file: SharedFile): string {
    return new URL(file.url, window.location.origin).toString();
}

/**
 * Where the shared-files cards belong. Files of one turn share an anchor (the thread event its turn ended at) and form
 * one card after the last event entry at or before it. Files with no anchor, or none of whose events are loaded, form
 * one card at the end. `after` is keyed by the entry's index.
 */
export function placeSharedFiles(entries: ReadonlyArray<{ type: string; item?: { sequence: number } }>, files: SharedFile[]): { after: Map<number, SharedFile[][]>; trailing: SharedFile[] } {
    const groups = new Map<number | null, SharedFile[]>();
    files.forEach((file) => groups.set(file.anchorSequence, [...(groups.get(file.anchorSequence) ?? []), file]));

    const after = new Map<number, SharedFile[][]>();
    const trailing: SharedFile[] = [];

    groups.forEach((group, anchor) => {
        let index = -1;

        entries.forEach((entry, position) => {
            if (anchor !== null && entry.type === 'event' && entry.item !== undefined && entry.item.sequence <= anchor) {
                index = position;
            }
        });

        if (index === -1) {
            trailing.push(...group);
        } else {
            after.set(index, [...(after.get(index) ?? []), group]);
        }
    });

    return { after, trailing };
}

export type FileUpdate = { file: SharedFile; version: SharedFile['versions'][number] };

/**
 * Where each later version of a shared file shows: in the "Updated" row after the last event entry at or before the
 * event it changed after. A version with no anchor, or none of whose events are loaded, goes at the end.
 */
export function placeFileUpdates(entries: ReadonlyArray<{ type: string; item?: { sequence: number } }>, files: SharedFile[]): { after: Map<number, FileUpdate[]>; trailing: FileUpdate[] } {
    const after = new Map<number, FileUpdate[]>();
    const trailing: FileUpdate[] = [];

    files.flatMap((file) => file.versions.map((version) => ({ file, version }))).sort((a, b) => a.version.createdAt.localeCompare(b.version.createdAt)).forEach((update) => {
        const anchor = update.version.anchorSequence;
        let index = -1;

        entries.forEach((entry, position) => {
            if (anchor !== null && entry.type === 'event' && entry.item !== undefined && entry.item.sequence <= anchor) {
                index = position;
            }
        });

        if (index === -1) {
            trailing.push(update);
        } else {
            after.set(index, [...(after.get(index) ?? []), update]);
        }
    });

    return { after, trailing };
}

/** One update per file, the newest version of each, in the order the files first changed. */
export function newestUpdates(updates: FileUpdate[]): FileUpdate[] {
    return [...new Map(updates.map((update) => [update.file.id, update])).values()];
}

/**
 * Claude puts a shared file in its Markdown by a relative path (`![](report.png)`, `.yak-artifacts/shared/report.png`), which
 * the browser would resolve against the thread page. Each relative image source whose file name is a shared file's name
 * gets that file's URL, or becomes a link to the file when it is not an image; every other source is left as written.
 */
export function linkSharedImages(html: string, files: ReadonlyMap<string, Pick<SharedFile, 'kind' | 'url'>>): string {
    if (files.size === 0 || !html.includes('<img')) {
        return html;
    }

    return html.replace(/(<img\b[^>]*?\bsrc=")([^"]*)("[^>]*>)/gi, (match, prefix: string, src: string, suffix: string) => {
        if (/^([a-z][a-z0-9+.-]*:|\/)/i.test(src)) {
            return match;
        }

        const name = fileName(src);
        const file = files.get(name);

        if (file === undefined) {
            return match;
        }

        if (file.kind === 'image') {
            return `${prefix}${file.url}${suffix}`;
        }

        // `alt` keeps its HTML escaping, except that an attribute may hold a bare `<`.
        const label = /\balt="([^"]+)"/i.exec(match)?.[1].replaceAll('<', '&lt;') ?? name.replaceAll('&', '&amp;').replaceAll('<', '&lt;');

        return `<a href="${file.url}" target="_blank" rel="noopener noreferrer">${label}</a>`;
    });
}

function fileName(src: string): string {
    const name = src.split(/[?#]/)[0].split('/').pop() ?? '';

    try {
        return decodeURIComponent(name);
    } catch {
        return name;
    }
}

/** The people a card names: the given list, or the people who asked for the first version of each of its files. */
export function cardPeople(files: Pick<SharedFile, 'firstAskedBy'>[], askedBy?: PersonRef[]): PersonRef[] {
    const people = askedBy ?? files.flatMap((file) => file.firstAskedBy);

    return [...new Map(people.map((person) => [person.id ?? person.name, person])).values()];
}

export type RailVersion = { version: number; createdAt: string; askedBy: PersonRef[]; beforeOthersJoined: boolean };

/** Each version of a file, newest first, for the rail: version 1 is the file itself; one made before `sharedWorkStartedAt` is marked as from before others joined. */
export function railVersions(file: Pick<SharedFile, 'createdAt' | 'firstAskedBy' | 'versions'>, sharedWorkStartedAt: string | null): RailVersion[] {
    const all = [{ version: 1, createdAt: file.createdAt, askedBy: file.firstAskedBy }, ...file.versions];

    return all
        .map((entry) => ({ version: entry.version, createdAt: entry.createdAt, askedBy: entry.askedBy, beforeOthersJoined: sharedWorkStartedAt !== null && new Date(entry.createdAt) < new Date(sharedWorkStartedAt) }))
        .reverse();
}
