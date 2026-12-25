import { useEffect, useRef, useState } from 'react';
import { openingFragment } from '@/lib/initialFragment';
import { useIsWriting } from '@/threads/output/pageWriting';
import type { ThreadDecision } from '@/types/thread-decisions';
import type { SharedFile } from '@/types/threads';
import { ideaPageOf, isPageUnread, pageKey, pageToOpen } from './ideaPage';

type Address = 'nothing' | 'preview' | 'elsewhere';

/** What the address asks for. A panel or a message in it comes before the page of the idea. */
function addressOf(threadId: string): Address {
    const fragment = window.location.hash.slice(1) || openingFragment(threadId);

    return fragment === '' ? 'nothing' : fragment === 'panel=preview' ? 'preview' : 'elsewhere';
}

const targetOf = (page: SharedFile | null): string | null => (page === null ? null : `file:${page.id}`);

/** The page an idea opens with: worked out before the first paint, so Preview does not slide in after it. */
export function useOpeningIdeaPage({ isIdea, threadId, files, isDesktop, isRoomNeeded }: { isIdea: boolean; threadId: string; files: SharedFile[]; isDesktop: boolean; isRoomNeeded: boolean }): { target: string | null; address: Address } {
    const [opening] = useState(() => {
        const address = addressOf(threadId);
        const isShown = isIdea && (address === 'preview' || (address === 'nothing' && isDesktop && !isRoomNeeded));

        return { target: isShown ? targetOf(ideaPageOf(files)) : null, address };
    });

    return opening;
}

/**
 * Keeps the newest page of an idea beside its conversation while the person has not chosen something else. On a phone it
 * opens nothing, and says that a new page is there.
 */
export function useIdeaPage({ isIdea, files, decisions, opening, activeDockId, isDesktop, isPreviewVisible, isHeld, lastReadSequence, onOpen }: {
    isIdea: boolean;
    files: SharedFile[];
    decisions: ThreadDecision[];
    opening: { target: string | null; address: Address };
    activeDockId: string | null;
    isDesktop: boolean;
    isPreviewVisible: boolean;
    isHeld: boolean;
    lastReadSequence: number | null;
    /** Opens Preview on the target. */
    onOpen: (target: string) => void;
}): {
    /** The files for Preview: they stand still while the person writes on the page, so nothing under their hands changes. */
    previewFiles: SharedFile[];
    /** A phone's Preview tab marks a page that the person has not seen. */
    hasNewPage: boolean;
    /** The person chose what Preview shows. A pinned target is one version, so a newer page does not take over from it. */
    pick: (target: string, isPinned?: boolean) => void;
    /** The page to show when the person opens Preview without saying which; null leaves it to Preview. */
    target: string | null;
} {
    const isWriting = useIsWriting() && isIdea;
    const [heldFiles, setHeldFiles] = useState(files);
    if (!isWriting && heldFiles !== files) {
        setHeldFiles(files);
    }
    const previewFiles = isWriting ? heldFiles : files;
    const page = isIdea ? ideaPageOf(previewFiles, decisions) : null;
    const target = targetOf(page);
    const key = page === null ? null : pageKey(page);

    const [pickedTarget, setPickedTarget] = useState<string | null>(null);
    const [shownPage, setShownPage] = useState(opening.target);
    const [wasPreviewVisible, setWasPreviewVisible] = useState(isPreviewVisible);
    if (wasPreviewVisible !== isPreviewVisible) {
        setWasPreviewVisible(isPreviewVisible);
        // A pick counts until the person leaves Preview: the next opening asks for the newest page again.
        if (!isPreviewVisible && pickedTarget !== null) {
            setPickedTarget(null);
            setShownPage(null);
        }
    }
    const [seenKey, setSeenKey] = useState(() => (page !== null && !isPageUnread(page, lastReadSequence) ? key : null));
    const hasLookedElsewhere = useRef(opening.address === 'elsewhere');
    const open = pageToOpen({ page: target, shownPage, activeDockId, hasLookedElsewhere: hasLookedElsewhere.current, pickedTarget, isHeld: !isDesktop || isWriting || isHeld });

    useEffect(() => {
        if (activeDockId !== null) {
            hasLookedElsewhere.current = true;
        }
    }, [activeDockId]);

    useEffect(() => {
        if (open !== null) {
            setShownPage(open);
            onOpen(open);
        }
        // oxlint-disable-next-line react-hooks/exhaustive-deps -- opens each page once; the callback is new on every render
    }, [open]);

    const isPageVisible = isPreviewVisible && pickedTarget === null && shownPage === target;
    useEffect(() => {
        if (isPageVisible) {
            setSeenKey(key);
        }
    }, [isPageVisible, key]);

    const hasNewPage = key !== null && key !== seenKey && !isPageVisible;

    return {
        previewFiles,
        hasNewPage,
        pick: (picked, isPinned = false) => {
            setPickedTarget(picked === target && !isPinned ? null : picked);
            if (picked === target) {
                setShownPage(picked);
            }
        },
        target: pickedTarget === null || hasNewPage ? target : null,
    };
}
