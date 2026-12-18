import type { PersonRef } from '@/types/people';
import type { AttachmentData } from '@/types/tasks';

export type NoteSide = 'old' | 'new' | 'file';

export type NoteState = 'ready' | 'sent' | 'done' | 'outdated';

/** One note of a note set on a message; mirrors `ThreadMessagesData` (`NoteSetCard`). */
export type ThreadNoteSetItem = {
    id: number;
    number: number;
    surface: 'code' | 'shared_file' | 'app' | 'api_response';
    /** The repository path, the file name of a shared file, or the path of an API response. */
    path: string;
    /** `file` for a shared file. */
    side: NoteSide;
    /** 0 for a shared file. */
    startLine: number;
    endLine: number;
    /** Only on a shared-file note: the shared file's id and the version the note was pinned to. */
    artifactId?: string;
    version?: number;
    /** The place in words: the file name and the lines, such as `DealCard.tsx, lines 22 to 24`, or the file name and the element for a shared file. */
    where: string;
    /** The first line of the pinned range, cut to 80 characters. */
    quote: string;
    body: string;
    /** Set only in a thread with shared work. */
    author: PersonRef | null;
};

/** The frozen notes a message carries; mirrors `ThreadMessagesData` (`NoteSetCard`). */
export type ThreadNoteSet = { notes: ThreadNoteSetItem[] };

/** Where a note on code points; mirrors `ThreadNotesData` (`ThreadNoteItem`). */
export type CodeAnchor = { repo: string; path: string; side: NoteSide; startLine: number; endLine: number; lines: string[] };

/** The element of a shared file a note points at, in the version the person saw. */
export type SharedFileAnchor = { artifactId: string; fileName: string; version: number; yakId: string | null; selector: string; tag: string; text: string };

/** The element of the running app a note points at, on the page it was pinned on; the picture's address is null until it exists. */
/** `app` is the name of a non-default app, or null for the default app (and for notes made before apps existed). */
export type AppAnchor = { app: string | null; path: string; selector: string; tag: string; text: string; frameWidth: number; screenshotUrl: string | null };

/** The API response a note is about. `requestId` is the request that holds it now, or null once the request was deleted. */
export type ApiResponseAnchor = { responseId: string; requestId: string | null; /** The thread that owns the response: the page's own or a sub-thread's. */ threadId: string | null; /** The preview app that receives the request. */ app: string | null; requestName: string; method: string; path: string; status: number | null };

type ThreadNoteBase = {
    id: number;
    number: number;
    state: NoteState;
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
    /** The files a person attached to the note; their label is set once the note is sent. */
    attachments: AttachmentData[];
};

export type CodeNote = ThreadNoteBase & { surface: 'code'; anchor: CodeAnchor };

export type SharedFileNote = ThreadNoteBase & { surface: 'shared_file'; anchor: SharedFileAnchor };

export type AppNote = ThreadNoteBase & { surface: 'app'; anchor: AppAnchor };

export type ApiResponseNote = ThreadNoteBase & { surface: 'api_response'; anchor: ApiResponseAnchor };

/** A stored note as the Files view and the Preview tab read it; mirrors `ThreadNotesData` (`ThreadNoteItem`). */
export type ThreadNote = CodeNote | SharedFileNote | AppNote | ApiResponseNote;

/** The parts of a note a reader needs, kept apart per surface so `isCodeNote` can narrow the anchor. */
export type NoteParts<Keys extends keyof ThreadNoteBase = never> = Pick<CodeNote, 'surface' | 'anchor' | Keys> | Pick<SharedFileNote, 'surface' | 'anchor' | Keys> | Pick<AppNote, 'surface' | 'anchor' | Keys> | Pick<ApiResponseNote, 'surface' | 'anchor' | Keys>;

/** True for a note pinned to lines of code; narrows the note and its anchor. */
export function isCodeNote<Note extends { surface: string }>(note: Note): note is Extract<Note, { surface: 'code' }> {
    return note.surface === 'code';
}

/** True for a note pinned to an element of a shared file. */
export function isSharedFileNote<Note extends { surface: string }>(note: Note): note is Extract<Note, { surface: 'shared_file' }> {
    return note.surface === 'shared_file';
}

/** True for a note pinned to an element of the running app. */
export function isAppNote<Note extends { surface: string }>(note: Note): note is Extract<Note, { surface: 'app' }> {
    return note.surface === 'app';
}

/** True for a note about an API response. */
export function isApiResponseNote<Note extends { surface: string }>(note: Note): note is Extract<Note, { surface: 'api_response' }> {
    return note.surface === 'api_response';
}

/** The answer of `GET threads/{thread}/notes`. */
export type ThreadNotesResponse = { notes: ThreadNote[]; waitingSendKeys: string[] };
