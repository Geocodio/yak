import type { PersonRef } from '../../types/people.ts';
import { namesSentence } from './people.ts';

export type Places = { threadId: string; files: { id: string; name: string }[]; subThreads: { threadId: string; title: string }[] };

/** The words for an output in the join chip: a file's name, the running app, a sub-thread's preview or a code file. */
export function placeOf(target: string, places: Places): string {
    if (target === 'app') {
        return 'the running app';
    }

    if (target.startsWith('file:')) {
        return places.files.find((file) => `file:${file.id}` === target)?.name ?? 'a shared file';
    }

    if (target.startsWith('thread:')) {
        const threadId = target.slice('thread:'.length);

        if (threadId === places.threadId) {
            return 'the running app';
        }

        const title = places.subThreads.find((subThread) => subThread.threadId === threadId)?.title;

        return title === undefined ? 'a preview' : `the preview of ${title}`;
    }

    if (target.startsWith('code:')) {
        return target.slice('code:'.length).split('/').pop() ?? 'a file';
    }

    return 'an output';
}

export function joinChipText(people: PersonRef[]): { names: string; verb: 'is' | 'are' } {
    return { names: namesSentence(people), verb: people.length === 1 ? 'is' : 'are' };
}

export function followingLabel(person: PersonRef): string {
    return `Following ${person.firstName} · same page`;
}

export function followTooltip(person: PersonRef, isFollowing: boolean): string {
    return isFollowing ? `Stop following ${person.firstName}` : `Follow ${person.firstName}`;
}
