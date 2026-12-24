import type { ThreadDecision } from '@/types/thread-decisions';
import type { SharedFile } from '@/types/threads';

/** Sums the idea up in words, so it is the page to look at only while there is no other one. */
const SUMMARY = 'where-are-we.html';

const savedAt = (file: SharedFile): string => file.versions.at(-1)?.createdAt ?? file.createdAt;

/**
 * The page an idea shows beside its conversation: the shared HTML file that was saved last, and of several saved
 * together the last one. While two pages wait for a pick it is one of them, because Preview shows both side by side.
 * The page that lost a pick does not come back.
 */
export function ideaPageOf(files: SharedFile[], decisions: Pick<ThreadDecision, 'state' | 'variants' | 'pick'>[] = []): SharedFile | null {
    const pages = files.filter((file) => file.kind === 'report' && file.name.toLowerCase().endsWith('.html'));
    const waiting = decisions.find((decision) => decision.state === 'variants')?.variants;
    const inQuestion = pages.find((file) => file.name === waiting?.a || file.name === waiting?.b);

    if (inQuestion !== undefined) {
        return inQuestion;
    }

    const lost = decisions.flatMap(({ pick, variants }) => (variants === null || (pick !== 'a' && pick !== 'b') ? [] : [variants[pick === 'a' ? 'b' : 'a']]));
    const shown = pages.filter((file) => !lost.includes(file.name));
    const others = shown.filter((file) => file.name !== SUMMARY);

    return (others.length > 0 ? others : shown).reduce<SharedFile | null>((newest, file) => (newest === null || savedAt(file) >= savedAt(newest) ? file : newest), null);
}

/** One saved state of a page; a new version is another key. */
export function pageKey(file: SharedFile): string {
    return `${file.id}@${file.versions.at(-1)?.version ?? 1}`;
}

/** Whether the page was saved after this person last looked at the thread. */
export function isPageUnread(file: SharedFile, lastReadSequence: number | null): boolean {
    const anchor = file.versions.at(-1)?.anchorSequence ?? file.anchorSequence;

    return lastReadSequence === null || anchor === null || anchor > lastReadSequence;
}

type Shown = {
    /** The page the idea has now. */
    page: string | null;
    /** The page that Preview was last asked to show by itself. */
    shownPage: string | null;
    activeDockId: string | null;
    /** A panel was open in this visit, or the address named something else to look at. */
    hasLookedElsewhere: boolean;
    /** What the person chose in Preview in place of the newest page. */
    pickedTarget: string | null;
    /** Now is a bad moment: on a phone, while the person writes on the page, or while a question needs the room. */
    isHeld: boolean;
};

/**
 * The page to open by itself, or null to leave everything as it is. The person is in charge once they chose another
 * panel, chose another target or closed Preview; opening Preview again hands it back.
 */
export function pageToOpen({ page, shownPage, activeDockId, hasLookedElsewhere, pickedTarget, isHeld }: Shown): string | null {
    if (page === null || isHeld) {
        return null;
    }

    const isPersonInCharge = activeDockId === 'preview' ? pickedTarget !== null : activeDockId !== null || hasLookedElsewhere;

    return isPersonInCharge || (activeDockId === 'preview' && shownPage === page) ? null : page;
}
