import type { PersonRef } from '@/types/people';

export type NoteSide = 'old' | 'new' | 'file';

export type NoteState = 'ready' | 'sent' | 'done' | 'outdated';

/** One note of a note set on a message; mirrors `ThreadMessagesData` (`NoteSetCard`). */
export type ThreadNoteSetItem = {
    id: number;
    number: number;
    surface: 'code';
    path: string;
    side: NoteSide;
    startLine: number;
    endLine: number;
    /** The place in words: the file name and the lines, such as `DealCard.tsx, lines 22 to 24`. */
    where: string;
    /** The first line of the pinned range, cut to 80 characters. */
    quote: string;
    body: string;
    /** Set only in a thread with shared work. */
    author: PersonRef | null;
};

/** The frozen notes a message carries; mirrors `ThreadMessagesData` (`NoteSetCard`). */
export type ThreadNoteSet = { notes: ThreadNoteSetItem[] };

/** A stored note as the Files view reads it; mirrors `ThreadNotesData` (`ThreadNoteItem`). */
export type ThreadNote = {
    id: number;
    number: number;
    state: NoteState;
    surface: 'code';
    anchor: { repo: string; path: string; side: NoteSide; startLine: number; endLine: number; lines: string[] };
    body: string;
    isMine: boolean;
    canEdit: boolean;
    /** Set only in a thread with shared work. */
    author: PersonRef | null;
    sendKey: string | null;
    sentAt: string | null;
    answeredAt: string | null;
    outcome: 'done' | 'not_done' | null;
    outcomeSummary: string | null;
    createdAt: string;
};

/** The answer of `GET threads/{thread}/notes`. */
export type ThreadNotesResponse = { notes: ThreadNote[]; waitingSendKeys: string[] };
