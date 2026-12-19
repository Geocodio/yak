/** Saving the memory file from the page: what the answer of the server means, and what the editor may do. Pure, so it is tested without a browser. */

export type MemoryCurrent = { number: number; content: string; by: string | null };

export type MemoryAnswer =
    | { kind: 'saved' }
    /** Somebody, a person or a run, saved a newer version than the one the editor started from. */
    | { kind: 'conflict'; current: MemoryCurrent | null }
    | { kind: 'too-long'; message: string }
    | { kind: 'locked'; message: string }
    | { kind: 'failed'; message: string };

const textOf = (value: unknown): string | null => (typeof value === 'string' && value.trim() !== '' ? value : null);

/** Reads the answer of `PUT memory`: 409 carries the version that moved on, other refusals carry a sentence. */
export function readMemoryAnswer(status: number, body: unknown): MemoryAnswer {
    const json = (typeof body === 'object' && body !== null ? body : {}) as Record<string, unknown>;
    const message = textOf(json.message) ?? textOf((json.errors as Record<string, unknown> | undefined)?.content) ?? (Array.isArray((json.errors as Record<string, unknown> | undefined)?.content) ? textOf(((json.errors as Record<string, string[]>).content)[0]) : null);

    if (status >= 200 && status < 300) {
        return { kind: 'saved' };
    }

    if (status === 409) {
        const raw = (json.current ?? json.version ?? json) as Record<string, unknown>;
        const number = Number(raw.number ?? raw.base_number);
        const by = textOf(raw.by) ?? textOf(raw.created_by) ?? textOf((raw.createdBy as { name?: unknown } | undefined)?.name);

        return { kind: 'conflict', current: Number.isFinite(number) && typeof raw.content === 'string' ? { number, content: raw.content, by } : null };
    }

    if (status === 422) {
        return { kind: 'too-long', message: message ?? 'The memory is over its limit.' };
    }

    if (status === 423) {
        return { kind: 'locked', message: message ?? 'A run is working and may change this file. Try again when it ends.' };
    }

    return { kind: 'failed', message: message ?? `Yak answered ${status}. Your text is still here.` };
}

export type EditorState = { isDirty: boolean; isTooLong: boolean; canSave: boolean; countText: string };

export function editorState(draft: string, saved: string, limit: number, isLocked: boolean, isSaving: boolean): EditorState {
    const isDirty = draft !== saved;
    const isTooLong = draft.length > limit;

    return { isDirty, isTooLong, canSave: isDirty && !isTooLong && !isLocked && !isSaving, countText: `${draft.length.toLocaleString('en-US')} of ${limit.toLocaleString('en-US')} characters` };
}

/** What stands in the editor after the saved version changed under it. A clean editor follows; a dirty one is left alone and the person is told. */
export function followSaved(draft: string, previousSaved: string, nextSaved: string): { draft: string; isBehind: boolean } {
    if (draft === previousSaved) {
        return { draft: nextSaved, isBehind: false };
    }

    return { draft, isBehind: nextSaved !== previousSaved && nextSaved !== draft };
}

/** A line to add to the memory: a bullet at the end of the file. */
export function addNote(memory: string, note: string): string {
    const line = `- ${note.trim().replace(/^[-*]\s+/, '')}`;

    return memory.trim() === '' ? `${line}\n` : `${memory.replace(/\n*$/, '')}\n${line}\n`;
}
