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

export type StartedThread = { id: string; title: string; url: string; label: string; tone: string };

/** Mirrors App\Http\Resources\AskMessageData::from(). */
export type AskMessage = AskProgress & {
    question: string;
    answer: string | null;
    /** Null while Claude still writes. */
    answerHtml: string | null;
    isNew: boolean;
    seconds: number | null;
    thread: StartedThread | null;
    pagePath: string | null;
    pageTitle: string | null;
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
    /** After this many days a question is deleted. */
    keepDays: number;
};

/** Mirrors App\Http\Resources\AskSetupData::account(). */
export type AskAccount = { pickedAccountId: number | null; accountId: number | null };
