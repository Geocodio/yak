import type { AttachmentData } from './tasks';

export type AskState = 'waiting' | 'running' | 'answered' | 'failed' | 'stopped';

/** How far a question is, without any of its text. Mirrors App\Http\Resources\AskMessageData::progress(). */
export type AskProgress = {
    id: number;
    state: AskState;
    /** What Yak does now, such as "Reading a thread". */
    activity: string | null;
    failure: string | null;
    /** Whether another account, or a new token, is the way out. */
    isAccountProblem: boolean;
    retryAt: string | null;
};

export type StartedThread = { id: string; title: string; url: string; label: string; tone: string; repo: string | null; isPrivate: boolean };

export type PreparedThread = { title: string; description: string; /** Null when Yak could not tell: the person picks one. */ repo: string | null; kind: 'fix' | 'research'; /** The files of the conversation that Yak wants to take along. */ files: number[] };

export type AskPicture = { id: number; title: string; /** Drawn by Yak, in the colors of the page. Otherwise a screenshot. */ isDrawing: boolean; width: number; height: number };

/** Mirrors App\Http\Resources\AskMessageData::from(). */
export type AskMessage = AskProgress & {
    question: string;
    answer: string | null;
    /** Null while Claude still writes. */
    answerHtml: string | null;
    isNew: boolean;
    seconds: number | null;
    thread: StartedThread | null;
    /** The thread that Yak prepared with this answer, until the person starts it. */
    threadDraft: PreparedThread | null;
    pictures: AskPicture[];
    /** The files the person sent with the question. */
    attachments: AttachmentData[];
    pagePath: string | null;
    pageTitle: string | null;
    /** The repository of the thread that was open. */
    pageRepository: string | null;
    /** Connections with sensitive data that the answer can hold. A thread from it is private. */
    sensitiveConnections: string[];
    askedAt: string;
};

export type AskRepository = { slug: string; name: string; isPublic: boolean };

/** Mirrors App\Http\Resources\AskSetupData::for(). */
export type AskSetup = {
    /** The account the next question runs on; null while none is ready. */
    accountName: string | null;
    repositories: AskRepository[];
    defaultRepository: string | null;
    isPrivateByDefault: boolean;
};

/** Mirrors App\Http\Resources\AskSetupData::account(). */
export type AskAccount = { pickedAccountId: number | null; accountId: number | null };
