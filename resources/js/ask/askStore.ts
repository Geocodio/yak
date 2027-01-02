import { useSyncExternalStore } from 'react';
import { previewKind } from '@/components/attachments/previewKind';
import { holdChannel } from '@/components/async/useLiveProps';
import { csrfToken } from '@/lib/csrfToken';
import { fetchJsonWithRetry } from '@/lib/fetchJsonWithRetry';
import { refreshThreadList } from '@/lib/threadStar';
import { index, seen, stop as stopRoute, store as storeRoute } from '@/routes/ask';
import { store as threadsStore } from '@/routes/ask/threads';
import { getEcho } from '@/threads/realtime/echo';
import { pollWhileVisible } from '@/threads/realtime/pollWhileVisible';
import type { AskMessage, AskProgress, AskSetup, PreparedThread } from '@/types/ask';
import type { AttachmentData } from '@/types/tasks';
import { descriptionFrom, factOfFile, factsFrom, isAllInTitle, kindFrom, pictureLabels, picturesIn, repositoryFrom, repositoryOfAnswer, shortAnswer, titleFrom, withoutLabels, type Fact, type ThreadKind } from './askText';
import { forgetDrawings, pngOfDrawing } from './pictures';
import { isTyping } from './page';
import { isOpen, withGrowth, withProgress, withRead } from './progress';

export type AskPage = { path: string; title: string };

/** A question or a piece of work that the server does not have yet. */
export type Unsent = { /** Goes along, so the server takes a second try for the same one. */ key: string; kind: 'question' | 'thread'; text: string; page: AskPage | null; /** `draft` waits for the person, who still changes the thread. */ status: 'sending' | 'offline' | 'failed' | 'draft'; error: string | null; /** The question that failed, whose place this one takes. */ insteadOf?: number; /** The person put the form of this work away. */ isPutAway?: boolean; /** The files that go along, as the page shows them. */ attachments?: AttachmentData[]; /** Whether this tab holds files that the server does not have. */ hasUploads?: boolean; /** The files went with a reload, so it cannot be sent as it is. */ isLost?: boolean };

/** A file the person attached, with the label that the text uses for it. */
export type Upload = { file: File; ref: string };

/** A thread that the person can still change before anybody else reads it. */
export type ThreadDraft = { sendKey: string; title: string; /** Whether the person saw the title in the form, so that it stays. */ hasSeenTitle?: boolean; repo: string | null; mode: ThreadKind; /** Null until the person picks one: the server then uses what they prefer. */ visibility: 'team' | 'private' | null; facts: Fact[]; /** The person's own words beside the facts. */ added: string; isStarting: boolean; error: string | null; isAccountProblem: boolean };

export type AskSnapshot = {
    load: 'loading' | 'ready' | 'failed';
    messages: AskMessage[];
    setup: AskSetup | null;
    unsent: Unsent[];
    /** By the id of the question, or by the key of unsent work. */
    drafts: Record<string, ThreadDraft>;
    isOpen: boolean;
    /** The question to show when the conversation opens; `turn` shows it again. */
    reveal: { id: number; turn: number } | null;
    isOnline: boolean;
    /** Text and files on their way into the question box. */
    fill: { text: string; files: File[] } | null;
    /** The short text that comes out beside the yak. */
    peek: { text: string; turn: number } | null;
    move: { name: 'tap' | 'hop' | 'shake'; turn: number } | null;
};

const SEND_TIMEOUT_MS = 20_000;
/** Eight large files on a slow connection. */
const UPLOAD_TIMEOUT_MS = 300_000;
const LOST_FILES = 'The files were not sent before this page was reloaded. Attach them again.';
const PEEK_MS = 4_500;
/** The fallback while an answer is on its way and no live event comes. */
const POLL_MS = 5_000;
const RETRY_OFFLINE_MS = 15_000;
const UNSENT_KEY = 'yak:ask-unsent';

let snapshot: AskSnapshot = { load: 'loading', messages: [], setup: null, unsent: [], drafts: {}, isOpen: false, reveal: null, isOnline: true, fill: null, peek: null, move: null };
const listeners = new Set<() => void>();
let personId: number | null = null;
let turn = 0;
let lastEventAt = 0;
let peekTimer: ReturnType<typeof setTimeout> | undefined;
let reading: Promise<void> | null = null;
let readsAgain = false;
/** Counts what the page put in the conversation without a read: its own questions and live changes. A read that began before one may not know it yet. */
let kept = 0;

function set(change: Partial<AskSnapshot>): void {
    snapshot = { ...snapshot, ...change };
    listeners.forEach((listener) => listener());
}

const subscribe = (listener: () => void): (() => void) => {
    listeners.add(listener);

    return () => listeners.delete(listener);
};

export function useAsk(): AskSnapshot {
    return useSyncExternalStore(subscribe, () => snapshot);
}

export const askSnapshot = (): AskSnapshot => snapshot;

const newKey = (): string => crypto.randomUUID?.() ?? '10000000-1000-4000-8000-100000000000'.replace(/[018]/g, (digit) => (Number(digit) ^ (crypto.getRandomValues(new Uint8Array(1))[0] & (15 >> (Number(digit) / 4)))).toString(16));

export function playYak(name: 'tap' | 'hop' | 'shake'): void {
    set({ move: { name, turn: ++turn } });
}

function peek(text: string): void {
    clearTimeout(peekTimer);
    set({ peek: { text, turn: ++turn } });
    peekTimer = setTimeout(() => set({ peek: null }), PEEK_MS);
}

/* ---------- what the server has ---------- */

type Read = { messages: AskMessage[]; setup: AskSetup };

/** Says whose page this is. The server refuses it when somebody else is logged in by now. */
const ofPerson = (): Record<string, string> => (personId === null ? {} : { 'X-Ask-Person': String(personId) });

/** Reads the conversation. A call during a read makes one more read after it, so the last change is always seen. */
export function readConversation(): Promise<void> {
    if (reading !== null) {
        readsAgain = true;

        return reading;
    }

    const before = kept;
    reading = fetchJsonWithRetry<Read>(index.url(), { headers: ofPerson() })
        .then((read) => {
            if (kept === before) {
                tell(read.messages, read.setup);
            } else {
                readsAgain = true;
            }
        })
        .catch(() => {
            // What the page shows already stays; the next event or poll reads again.
            if (snapshot.load !== 'ready') {
                set({ load: 'failed' });
            }
        })
        .finally(() => {
            reading = null;

            if (readsAgain) {
                readsAgain = false;
                void readConversation();
            }
        });

    return reading;
}

export function readAgain(): void {
    set({ load: 'loading' });
    void readConversation();
}

/** Takes a read, and lets the yak say what ended since the last one. */
function tell(read: AskMessage[], setup: AskSetup): void {
    const ended = snapshot.load !== 'ready' ? undefined : read.filter((message) => message.isNew && !snapshot.messages.some((shown) => shown.id === message.id && shown.isNew)).at(-1);
    set({ load: 'ready', messages: withRead(snapshot.messages, read), setup });
    openPrepared();

    if (snapshot.isOpen) {
        markSeen();
    } else if (ended !== undefined) {
        playYak(ended.state === 'failed' ? 'shake' : 'hop');
        peek(ended.state === 'failed' ? 'No answer this time.' : shortAnswer(ended.answer ?? ''));
    }
}

/** Tells the server what the person saw. The page takes the number away at once, and only when somebody looks. */
export function markSeen(): void {
    const upTo = snapshot.messages.filter((message) => message.isNew).at(-1)?.id;

    if (upTo === undefined || document.visibilityState !== 'visible') {
        return;
    }

    set({ messages: snapshot.messages.map((message) => (message.isNew ? { ...message, isNew: false } : message)) });
    void send(seen.url(), { up_to: upTo }).catch(() => undefined);
}

/* ---------- sending ---------- */

class Refused extends Error {
    constructor(message: string, readonly field?: string) {
        super(message);
    }
}

/** Posts JSON, or a form when files go along. A refusal of the server throws a sentence for the person; a lost connection throws what `fetch` threw. */
async function send<T>(url: string, body: Record<string, unknown> | FormData): Promise<T | null> {
    const response = await fetch(url, {
        method: 'POST',
        headers: { Accept: 'application/json', ...ofPerson(), ...(body instanceof FormData ? {} : { 'Content-Type': 'application/json' }), 'X-XSRF-TOKEN': csrfToken(), 'X-Requested-With': 'XMLHttpRequest' },
        credentials: 'same-origin',
        body: body instanceof FormData ? body : JSON.stringify(body),
        signal: AbortSignal.timeout(body instanceof FormData ? UPLOAD_TIMEOUT_MS : SEND_TIMEOUT_MS),
    });

    if (response.ok) {
        return response.status === 204 ? null : ((await response.json()) as T);
    }

    if (response.status === 401 || response.status === 419) {
        throw new Refused('You are logged out. Reload the page and log in again.');
    }

    if (response.status === 409) {
        throw new Refused('Somebody else is logged in here now. Reload the page.');
    }

    if (response.status === 429) {
        throw new Refused('That was a lot at once. Try again in a minute.');
    }

    const answer = (await response.json().catch(() => null)) as { errors?: Record<string, string[]> } | null;

    const [field, sentences] = Object.entries(answer?.errors ?? {})[0] ?? [];

    throw new Refused(sentences?.[0] ?? 'Yak could not take this. Try again.', field);
}

/** The files of what is not sent yet, by its key. A browser keeps no files over a reload. */
const uploads = new Map<string, Upload[]>();

function holdUploads(key: string, files: Upload[]): Pick<Unsent, 'attachments' | 'hasUploads'> {
    if (files.length === 0) {
        return {};
    }
    uploads.set(key, files);

    return {
        hasUploads: true,
        attachments: files.map(({ file, ref }, id) => {
            const url = URL.createObjectURL(file);

            return { id, name: file.name, reference: ref, url, mimeType: file.type, size: file.size, isImage: ref.startsWith('Image'), previewKind: previewKind(file.type, file.name), downloadUrl: url };
        }),
    };
}

function forgetUploads(entry: Unsent | undefined): void {
    if (entry !== undefined && uploads.delete(entry.key)) {
        entry.attachments?.forEach(({ url }) => URL.revokeObjectURL(url));
    }
}

/** JSON, or a form when files go along. */
function bodyWith(fields: Record<string, string | number | null | (string | number)[]>, files: [name: string, file: Blob, filename: string][]): Record<string, unknown> | FormData {
    if (files.length === 0) {
        return fields;
    }
    const form = new FormData();
    Object.entries(fields).forEach(([name, value]) => (Array.isArray(value) ? value.forEach((item) => form.append(`${name}[]`, String(item))) : value !== null && form.append(name, String(value))));
    files.forEach(([name, file, filename]) => form.append(name, file, filename));

    return form;
}

const uploadsIn = (files: Upload[]): [string, Blob, string][] => files.map(({ file }) => ['attachments[]', file, file.name]);

/** Keeps what is not sent yet for a reload, with the draft that the person changed. Only this tab has it, until it is sent or the person logs out. */
function persist(): void {
    try {
        const kept = snapshot.unsent.map((entry) => (entry.status === 'sending' ? { ...entry, status: 'offline' as const } : entry));
        const drafts = Object.fromEntries(kept.flatMap(({ key }) => (snapshot.drafts[key] === undefined ? [] : [[key, { ...snapshot.drafts[key], isStarting: false }]])));

        if (kept.length === 0) {
            sessionStorage.removeItem(UNSENT_KEY);
        } else {
            sessionStorage.setItem(UNSENT_KEY, JSON.stringify({ personId, unsent: kept, drafts }));
        }
    } catch {
        // A browser that keeps nothing still sends it from this page.
    }
}

function setUnsent(unsent: Unsent[]): void {
    set({ unsent });
    persist();
}

function setDraft(key: string, draft: ThreadDraft): void {
    set({ drafts: { ...snapshot.drafts, [key]: draft } });
    persist();
}

const changeUnsent = (key: string, change: Partial<Unsent>): void => setUnsent(snapshot.unsent.map((entry) => (entry.key === key ? { ...entry, ...change } : entry)));

/** Forgets everything on the page of a person who logs out. */
export function forgetAsk(): void {
    snapshot.unsent.forEach(forgetUploads);
    setUnsent([]);
    closedDrafts.clear();
    forgetDrawings();
    set({ messages: [], drafts: {}, fill: null, peek: null, isOpen: false });
}

export function ask(text: string, page: AskPage | null, files: Upload[] = []): void {
    const question = text.trim();

    if (question === '') {
        return;
    }

    const key = newKey();
    const entry: Unsent = { key, kind: 'question', text: question, page, status: 'sending', error: null, ...holdUploads(key, files) };
    setUnsent([...snapshot.unsent, entry]);
    void sendQuestion(entry);
}

async function sendQuestion(entry: Unsent): Promise<void> {
    const files = uploads.get(entry.key) ?? [];

    try {
        const answer = await send<{ message: AskMessage }>(storeRoute.url(), bodyWith({ send_key: entry.key, question: entry.text, page_path: entry.page?.path ?? null, page_title: entry.page?.title.slice(0, 200) ?? null, instead_of: entry.insteadOf ?? null, ...(files.length === 0 ? {} : { attachment_refs: files.map(({ ref }) => ref) }) }, uploadsIn(files)));

        if (answer !== null) {
            keep(answer.message, entry.insteadOf);
        }
        setUnsent(snapshot.unsent.filter((other) => other.key !== entry.key));
        forgetUploads(entry);
    } catch (failure) {
        changeUnsent(entry.key, failure instanceof Refused ? { status: 'failed', error: failure.message } : { status: 'offline', error: null });
    }
}

/** Puts a message of an answer in the conversation, in the place of the one it replaces. */
function keep(message: AskMessage, insteadOf?: number): void {
    kept++;
    set({ messages: [...snapshot.messages.filter((other) => other.id !== message.id && other.id !== insteadOf), message].sort((a, b) => a.id - b.id) });
}

/** Sends a question again that got no answer. The new one takes its place. */
export function askAgain(message: AskMessage): void {
    const page = message.pagePath === null ? null : { path: message.pagePath, title: message.pageTitle ?? '' };
    const entry: Unsent = { key: newKey(), kind: 'question', text: message.question, page, status: 'sending', error: null, insteadOf: message.id, /* The server has them. */ attachments: message.attachments };
    setUnsent([...snapshot.unsent, entry]);
    void sendQuestion(entry);
}

export function sendAgain(entry: Unsent): void {
    changeUnsent(entry.key, { status: 'sending', error: null });

    if (entry.kind === 'thread') {
        void startThread(entry.key);
    } else {
        void sendQuestion(entry);
    }
}

/** Puts text and files in the question box and opens the conversation, where the person sends them. */
export function fillComposer(text: string, files: File[]): void {
    set({ fill: { text, files } });
    openConversation();
}

export const fillTaken = (): void => set({ fill: null });

/** The words of something whose files are lost go back into the question box, so the files can be attached again. */
export function writeAgain(entry: Unsent): void {
    dropUnsent(entry.key);
    fillComposer(withoutLabels(entry.text), []);
}

export function dropUnsent(key: string): void {
    forgetUploads(snapshot.unsent.find((entry) => entry.key === key));
    setUnsent(snapshot.unsent.filter((entry) => entry.key !== key));
    closeDraft(key);
}

let isFlushing = false;

/** Sends what waited for the connection, one after the other. */
async function flushOffline(): Promise<void> {
    if (isFlushing || !snapshot.unsent.some((entry) => entry.status === 'offline')) {
        return;
    }
    isFlushing = true;
    const sender = personId;

    try {
        const before = kept;
        const { messages, setup } = await fetchJsonWithRetry<Read>(index.url(), { retryDelaysMs: [], headers: ofPerson() });

        if (kept === before) {
            tell(messages, setup);
        }

        for (const entry of snapshot.unsent.filter((other) => other.status === 'offline')) {
            if (personId !== sender) {
                return;
            }
            changeUnsent(entry.key, { status: 'sending' });
            await (entry.kind === 'thread' ? startThread(entry.key) : sendQuestion(entry));
        }
    } catch {
        // Still no connection: the next try comes by itself.
    } finally {
        isFlushing = false;
    }
}

export async function stopQuestion(message: AskMessage): Promise<boolean> {
    try {
        await send(stopRoute.url(message.id), {});
        await readConversation();

        return true;
    } catch {
        return false;
    }
}

/* ---------- threads ---------- */

/** Drafts of answers that the person closed. They come back as they were. */
const closedDrafts = new Map<string, ThreadDraft>();

function draftOf(text: string, facts: Fact[], repo: string | null, added = ''): ThreadDraft {
    return { sendKey: newKey(), title: titleFrom(text), repo, mode: kindFrom(text), visibility: null, facts, added, isStarting: false, error: null, isAccountProblem: false };
}

/** Text of the person's own that is longer than its title goes along whole. */
const draftOfWork = ({ text, attachments = [] }: Unsent): ThreadDraft => draftOf(text, attachments.map(factOfFile), repositoryFrom(text, snapshot.setup?.repositories ?? [], snapshot.setup?.defaultRepository ?? null), isAllInTitle(text) ? '' : text.trim());

function draftOfPrepared(message: AskMessage, prepared: PreparedThread): ThreadDraft {
    const pictures = picturesIn(message.answer, snapshot.messages.flatMap((other) => other.pictures)).map((picture) => ({ text: picture.title, isTaken: true, picture }));

    // Files of several questions can have the same label, so they get new ones here.
    const files = snapshot.messages.flatMap((other) => other.attachments)
        .filter((file) => prepared.files.includes(file.id) || message.attachments.some(({ id }) => id === file.id))
        .map((file, index) => ({ ...factOfFile({ ...file, reference: `${file.isImage ? 'Image' : 'File'} #${index + 1}` }), isTaken: prepared.files.includes(file.id) }));

    return { ...draftOf(prepared.title, [...files, ...pictures], prepared.repo, prepared.description), title: prepared.title, mode: prepared.kind };
}

/** Opens the thread that Yak prepared with its newest answer, unless the person closed it. The form of an earlier one closes and keeps its words. */
function openPrepared(): void {
    const newest = snapshot.messages.filter((message) => !isOpen(message)).at(-1);

    if (newest === undefined || newest.state !== 'answered' || newest.threadDraft === null || newest.thread !== null || snapshot.drafts[newest.id] !== undefined || closedDrafts.has(String(newest.id))) {
        return;
    }

    if (!isTyping()) {
        snapshot.messages.filter((message) => message.threadDraft !== null && snapshot.drafts[message.id]?.isStarting === false).forEach((message) => closeDraft(String(message.id)));
    }
    openDraft(newest);
}

export function openDraft(message: AskMessage): void {
    const draft = closedDrafts.get(String(message.id)) ?? (message.threadDraft !== null ? draftOfPrepared(message, message.threadDraft) : undefined) ?? draftOf(message.question, factsFrom(message.question, message.answer, snapshot.messages.flatMap((other) => other.pictures), message.attachments), repositoryOfAnswer(message, snapshot.setup?.repositories ?? [], snapshot.setup?.defaultRepository ?? null));
    set({ drafts: { ...snapshot.drafts, [message.id]: draft } });
}

export function changeDraft(key: string, change: Partial<ThreadDraft>): void {
    const draft = snapshot.drafts[key];

    if (draft !== undefined) {
        setDraft(key, { ...draft, ...change });
    }
}

export function closeDraft(key: string): void {
    const { [key]: closed, ...drafts } = snapshot.drafts;

    if (closed !== undefined) {
        closedDrafts.set(key, { ...closed, isStarting: false, error: null });
    }
    set({ drafts });
}

/** Clear work from the palette becomes a thread at once. Without a repository to start in, the person picks one first. */
export function startWork(text: string, page: AskPage | null): void {
    const key = draftWork(text, page);

    if (snapshot.drafts[key].repo === null) {
        openConversation();
    } else {
        void startThread(key);
    }
}

/** Shows work as a thread that the person can still change. */
export function draftWork(text: string, page: AskPage | null, files: Upload[] = []): string {
    const key = newKey();
    setUnsent([...snapshot.unsent, { key, kind: 'thread', text: text.trim(), page, status: 'draft', error: null, ...holdUploads(key, files) }]);
    editWork(key);

    return key;
}

/** Closes the form of work that is not a thread yet. The work stays, with what the person changed. */
export const putWorkAway = (key: string): void => changeUnsent(key, { isPutAway: true });

export function editWork(key: string): void {
    const entry = snapshot.unsent.find((other) => other.key === key);

    if (entry !== undefined) {
        // The key of the text is the key of its thread, also after a reload.
        setDraft(key, { ...draftOfWork(entry), ...snapshot.drafts[key], sendKey: key });
        changeUnsent(key, { status: 'draft', error: null, isPutAway: false });
    }
}

/** Drawings go along as they look here; a screenshot is on the server. A drawing that cannot be painted goes along as its text. */
async function threadBody(facts: Fact[], own: Upload[], body: Record<string, string | number | null>): Promise<Record<string, unknown> | FormData> {
    const taken = facts.filter((fact) => fact.isTaken);
    const pictures = taken.flatMap((fact) => (fact.picture === undefined ? [] : [fact.picture]));
    const files = taken.flatMap((fact) => (fact.file === undefined ? [] : [fact.file]));
    // Files of work that no question has yet are still in this tab.
    const sent = own.filter(({ ref }) => files.some(({ reference }) => reference === ref));
    const known = own.length === 0 ? files : [];
    const painted = await Promise.all(pictures.filter((picture) => picture.isDrawing).map(async (picture) => ({ id: picture.id, png: await pngOfDrawing(picture).catch(() => null) })));

    return bodyWith({
        ...body,
        pictures: pictures.map(({ id }) => id),
        picture_refs: pictureLabels(facts),
        files: known.map(({ id }) => id),
        file_refs: known.map(({ reference }) => reference ?? ''),
        attachment_refs: sent.map(({ ref }) => ref),
    }, [...uploadsIn(sent), ...painted.flatMap(({ id, png }): [string, Blob, string][] => (png === null ? [] : [[`drawings[${id}]`, png, 'drawing.png']]))]);
}

/** Starts the thread of a draft. The server knows the key of the draft, so a second try never starts a second thread. */
export async function startThread(key: string, messageId?: number): Promise<void> {
    const entry = snapshot.unsent.find((other) => other.key === key);
    const draft = snapshot.drafts[key] ?? (entry === undefined ? undefined : { ...draftOfWork(entry), sendKey: entry.key });

    if (draft === undefined) {
        return;
    }

    setDraft(key, { ...draft, isStarting: draft.repo !== null, error: null, isAccountProblem: false });

    // The person has to pick the repository, so the form comes back.
    if (draft.repo === null) {
        editWork(key);

        return;
    }
    changeUnsent(key, { status: 'sending', error: null });

    try {
        const answer = await send<{ message: AskMessage }>(threadsStore.url(), await threadBody(draft.facts, uploads.get(key) ?? [], { send_key: draft.sendKey, message_id: messageId ?? null, title: draft.title.trim(), has_seen_title: draft.hasSeenTitle ? 1 : 0, repo: draft.repo, mode: draft.mode, visibility: draft.visibility, description: descriptionFrom(draft.title.trim(), draft.facts, draft.added) }));

        if (answer !== null) {
            keep(answer.message);
        }
        dropUnsent(key);
        refreshThreadList();

        if (!snapshot.isOpen) {
            peek('Thread started');
        }
    } catch (failure) {
        const error = failure instanceof Refused ? failure.message : 'Yak could not be reached. Check your connection and try again.';
        changeDraft(key, { isStarting: false, error, isAccountProblem: failure instanceof Refused && failure.field === 'account' });
        changeUnsent(key, { status: 'failed', error });

        if (!snapshot.isOpen) {
            playYak('shake');
            peek('The thread did not start.');
        }
    }
}

/* ---------- the conversation on the screen ---------- */

let focusBefore: Element | null = null;
let openedOn = '';

/** Opens at a question: the one asked for, else the first that ended since the person looked. */
export function openConversation(revealId?: number): void {
    const id = revealId ?? snapshot.messages.find((message) => message.isNew)?.id;

    if (!snapshot.isOpen) {
        focusBefore = document.activeElement;
        openedOn = window.location.pathname;
    }
    clearTimeout(peekTimer);
    set({ isOpen: true, peek: null, reveal: id === undefined ? null : { id, turn: ++turn } });
    markSeen();
    // The state of the threads in the conversation can be old.
    void readConversation();
}

export function closeConversation(): void {
    if (!snapshot.isOpen) {
        return;
    }
    set({ isOpen: false, reveal: null });

    // The page can take the focus again only after it stopped being inert.
    requestAnimationFrame(() => {
        if (focusBefore instanceof HTMLElement && focusBefore.isConnected) {
            focusBefore.focus({ preventScroll: true });
        }
        focusBefore = null;
    });
}

export function closeOnOtherPage(): void {
    if (window.location.pathname !== openedOn) {
        closeConversation();
    }
}

export const toggleConversation = (): void => (snapshot.isOpen ? closeConversation() : openConversation());

/** Connects the page of this person to the conversation: the first read, live events, the poll and the connection. */
export function connectAsk(userId: number): () => void {
    if (personId !== null && personId !== userId) {
        closedDrafts.clear();
        forgetDrawings();
        set({ load: 'loading', messages: [], setup: null, unsent: [], drafts: {}, isOpen: false, reveal: null, fill: null, peek: null });
    }
    personId = userId;
    set({ isOnline: navigator.onLine });

    try {
        const kept = JSON.parse(sessionStorage.getItem(UNSENT_KEY) ?? 'null') as { personId: number; unsent: Unsent[]; drafts: Record<string, ThreadDraft> } | null;

        if (kept?.personId === userId && snapshot.unsent.length === 0) {
            set({
                unsent: kept.unsent.map((entry) => (entry.hasUploads ? { ...entry, attachments: [], hasUploads: false, isLost: true, status: 'failed' as const, error: LOST_FILES } : entry)),
                drafts: { ...snapshot.drafts, ...kept.drafts },
            });
        } else if (kept !== null && kept.personId !== userId) {
            sessionStorage.removeItem(UNSENT_KEY);
        }
    } catch {
        // Nothing was kept.
    }

    void readConversation().then(flushOffline);
    const setOnline = () => {
        set({ isOnline: navigator.onLine });

        if (navigator.onLine) {
            void readConversation().then(flushOffline);
        }
    };
    const onVisible = () => {
        if (snapshot.isOpen) {
            markSeen();
        }
    };
    window.addEventListener('online', setOnline);
    window.addEventListener('offline', setOnline);
    document.addEventListener('visibilitychange', onVisible);
    const retry = setInterval(() => void flushOffline(), RETRY_OFFLINE_MS);
    const stopPolling = pollWhileVisible(() => {
        if (snapshot.messages.some(isOpen) && Date.now() - lastEventAt > POLL_MS) {
            void readConversation();
        }
    }, { intervalMs: POLL_MS });

    const channel = `user.${userId}`;
    const apply = ({ messages, needsRead }: { messages: AskMessage[]; needsRead: boolean }) => {
        lastEventAt = Date.now();
        set({ messages });

        if (needsRead) {
            void readConversation();
        }
    };
    const onChanged = (progress: AskProgress) => {
        const change = withProgress(snapshot.messages, progress);

        // A change that needs a read gets a newer one anyway.
        if (!change.needsRead) {
            kept++;
        }
        apply(change);
    };
    const onGrew = (growth: { id: number; offset: number; text: string }) => apply(withGrowth(snapshot.messages, growth));
    // Events that came while the socket was away are lost, so every new subscription reads once.
    const onSubscribed = () => void readConversation();
    const subscription = getEcho()?.private(channel).listen('.pusher:subscription_succeeded', onSubscribed).listen('.ask.changed', onChanged).listen('.ask.grew', onGrew);
    const release = subscription === undefined ? null : holdChannel(channel);

    return () => {
        window.removeEventListener('online', setOnline);
        window.removeEventListener('offline', setOnline);
        document.removeEventListener('visibilitychange', onVisible);
        clearInterval(retry);
        stopPolling();
        subscription?.stopListening('.pusher:subscription_succeeded', onSubscribed).stopListening('.ask.changed', onChanged).stopListening('.ask.grew', onGrew);
        release?.();
    };
}
