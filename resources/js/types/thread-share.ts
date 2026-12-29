import type { PersonRef } from '@/types/people';

export type ThreadShareMode = 'only_me' | 'people' | 'everyone';

/** Mirrors `ThreadShareController::show`. */
export type ThreadShareState = {
    mode: ThreadShareMode;
    userIds: number[];
    people: { id: number; name: string; role: string | null }[];
    secretFiles: string[];
    memoryFolder: string | null;
    memoryFiles: string[];
    /** The thread has recorded API responses; sharing shares them. */
    hasApiResponses: boolean;
};

/** Mirrors `ThreadAccessRequestData::openFor`: the requests the owner can decide on. */
export type ThreadAccessRequests = {
    requests: { id: number; person: PersonRef }[];
    secretFiles: string[];
};

/** Mirrors `ThreadUnavailableData::for`: a link that does not open for this person. */
export type ThreadUnavailableData = {
    subject: 'thread' | 'file' | 'page';
    state: 'private' | 'missing';
    threadId: string | null;
    owner: { name: string; firstName: string } | null;
    request: 'none' | 'pending' | 'declined';
};
