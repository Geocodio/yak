import { useCallback, useEffect, useLayoutEffect, useRef, useState, type RefObject } from 'react';
import { followStep } from './followStep';
import { NEAR_BOTTOM_PIXELS, readerLeftBottom } from './readerLeftBottom';

const DETACHED_BOTTOM_PIXELS = 4;
const READER_SCROLL_WINDOW_MS = 500;
const INTERACT_HOLD_MS = 1000;
/** A little longer than a fold takes to open (`--motion-fold`). */
const FOLD_MS = 300;

/**
 * A card in the `footer` element after the content is followed like content: it is scrolled into view when the reader is at the bottom, and raises `hasNew` when the reader has scrolled up.
 * Opens the conversation at the newest message (unless `startAtBottom` is false) and follows new content while the reader is at the bottom.
 * A reader who leaves the page at the bottom is back at the newest message when the page shows again; one who scrolled up stays where they were.
 * Only scrolling decides whether the reader follows: a reader who scrolled up stays put, and `hasNew` then says that
 * content arrived below. A click inside the content holds the follow for a moment. A row the reader opens there leaves
 * them where they are: what it shows below the view does not scroll by, and following resumes once they are back at the
 * bottom, also when folding the row brings them there. With `latestKey`, only a new key raises `hasNew`,
 * so an image loading or a row re-rendering above never claims a reply that is not there.
 * While `isStreaming`, growth is followed with a short eased scroll instead of a jump (a jump when the reader prefers
 * reduced motion); an ease in flight when streaming ends runs on to the bottom instead of snapping; a wheel, touch or key scroll by the reader stops the follow at once.
 * The ease's own scrolling never counts as the reader leaving the bottom, however large the gap it is closing.
 * A card in the footer marked `data-rests-at-top` that is taller than the view is read from its top: the bottom the reader
 * follows is then where that card starts, and a reader further down in it stays there.
 * `leaveBottom` detaches the reader before a scroll the page starts for them, such as a jump up to a message, so
 * content that grows during that scroll does not pull the view back to the bottom.
 */
export function useStickToBottom(threadId: string, startAtBottom = true, latestKey?: string, isStreaming = false): { scroller: RefObject<HTMLDivElement | null>; content: RefObject<HTMLDivElement | null>; footer: RefObject<HTMLDivElement | null>; hasNew: boolean; jumpToNewest: () => void; leaveBottom: () => void } {
    const scroller = useRef<HTMLDivElement>(null);
    const content = useRef<HTMLDivElement>(null);
    const footer = useRef<HTMLDivElement>(null);
    const isAtBottom = useRef(true);
    const [hasNew, setHasNew] = useState(false);
    const hasLatestKey = useRef(latestKey !== undefined);
    const seenKey = useRef(latestKey);
    const isStreamingRef = useRef(isStreaming);
    isStreamingRef.current = isStreaming;
    const finishFollow = useRef<() => void>(() => {});
    const reattach = useRef<() => void>(() => {});
    const detach = useRef<() => void>(() => {});

    // Before the first paint, so a thread never shows at the top for a frame before it moves to the newest message.
    useLayoutEffect(() => {
        const box = scroller.current;
        const inner = content.current;

        if (box === null || inner === null) {
            return;
        }

        const footerElement = footer.current;
        // From layout offsets, which a card that is still moving into place does not change.
        const restingTop = (): number => {
            const end = box.scrollHeight - box.clientHeight;
            const card = footerElement?.querySelector<HTMLElement>('[data-rests-at-top]') ?? null;

            return footerElement === null || card === null || card.offsetHeight <= box.clientHeight ? end : Math.min(end, footerElement.offsetTop + card.offsetTop);
        };

        isAtBottom.current = startAtBottom;
        setHasNew(false);

        if (startAtBottom) {
            box.scrollTop = restingTop();
        }

        let height = inner.offsetHeight;
        let footerHeight = footerElement?.offsetHeight ?? 0;
        let wasFooterPinned = box.dataset.footerPinned;
        let holdUntil = 0;
        // Set by a click on a control that opens or folds something, until the content has grown past the bottom from it.
        let isOpening = false;
        // When the fold has had its time to open, counted from its first growth. What grows after that is new content.
        let openingUntil: number | null = null;
        // A slow device can need longer than these times, so a click also holds for as long as its fold still moves.
        let movingFold: EventTarget | null = null;
        const isFoldMoving = (): boolean => isOpening && movingFold instanceof Element && movingFold.isConnected;
        const isHolding = (): boolean => Date.now() < holdUntil || isFoldMoving();
        // The scroll height the follow last pinned or measured. A scroll event that sees another height ran after the
        // content grew, so its distance from the bottom is the growth and not the reader leaving; the resize observer
        // follows that growth instead.
        let pinnedHeight = box.scrollHeight;
        const toBottom = (): void => {
            pinnedHeight = box.scrollHeight;
            box.scrollTop = Math.max(box.scrollTop, restingTop());
        };

        let lastScrollTop = box.scrollTop;
        let frame = 0;
        let lastFrameAt = 0;
        // An eased follow is owed from its start until it reaches the bottom or the reader stops it, a click hold
        // included. A scroll that does not move up meanwhile is the follow's own, however far the gap still is.
        let isEasing = false;
        const stopFollow = (): void => {
            cancelAnimationFrame(frame);
            frame = 0;
            isEasing = false;
        };
        // Each frame closes part of the gap to the bottom. The position written here is recorded as the follow's own,
        // so the scroll event it raises is never read as the reader.
        const followFrame = (now: number): void => {
            frame = 0;

            if (isHolding()) {
                resumeAfterHold();
                return;
            }

            const target = restingTop();

            if (!isAtBottom.current || target <= box.scrollTop + 0.5) {
                isEasing = false;
                return;
            }

            pinnedHeight = box.scrollHeight;
            box.scrollTop = followStep(box.scrollTop, target, (now - lastFrameAt) / 1000);
            lastScrollTop = box.scrollTop;
            lastFrameAt = now;
            frame = requestAnimationFrame(followFrame);
        };
        const follow = (): void => {
            isEasing = true;

            if (frame === 0) {
                lastFrameAt = performance.now();
                frame = requestAnimationFrame(followFrame);
            }
        };
        finishFollow.current = () => {
            stopFollow();

            if (isAtBottom.current) {
                toBottom();
                lastScrollTop = box.scrollTop;
            }
        };
        // A reader who scrolled up stays detached until back within a few pixels of the bottom.
        let isDetached = false;
        let isReaderActive = false;
        let wasAtBottom = false;
        let scrollTopAtInput = 0;
        let lastReaderInputAt = 0;
        let settleFrame = 0;
        const distanceFromBottom = (): number => restingTop() - box.scrollTop;
        // The click hold ends on its own: following resumes then if the reader is still at the bottom.
        let holdTimer = 0;
        const resumeAfterHold = (): void => {
            clearTimeout(holdTimer);
            holdTimer = window.setTimeout(catchUp, Math.max(0, holdUntil - Date.now()) + 10);
        };
        const catchUp = (): void => {
            if (!isAtBottom.current || isReaderActive || distanceFromBottom() <= 0.5) {
                return;
            }

            if (isHolding()) {
                resumeAfterHold();

                return;
            }

            if (isStreamingRef.current && !window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
                follow();
            } else {
                toBottom();
                lastScrollTop = box.scrollTop;
            }
        };
        reattach.current = () => {
            isDetached = false;
            isReaderActive = false;
            isAtBottom.current = true;
            holdUntil = 0;
            isOpening = false;
            catchUp();
        };
        detach.current = () => {
            stopFollow();
            clearTimeout(holdTimer);
            holdUntil = 0;
            isOpening = false;
            isDetached = true;
            isAtBottom.current = false;
        };
        // The input only stops the eased loop; where the view ended up decides whether the reader left the bottom.
        const settleReaderInput = (): void => {
            settleFrame = 0;
            isReaderActive = false;

            if (readerLeftBottom({ scrollTopAtInput, scrollTopNow: box.scrollTop, distanceFromBottom: distanceFromBottom() })) {
                if (box.scrollTop < scrollTopAtInput) {
                    isDetached = true;
                }

                isAtBottom.current = false;
            } else if (wasAtBottom && !isDetached) {
                // A wheel handler can already see the scroll it started, so a short scroll up reads as no movement
                // here; the scroll events of the input saw it move up, and that keeps the reader where they went.
                isAtBottom.current = true;
                catchUp();
            }
        };
        const beginReaderInput = (): void => {
            lastReaderInputAt = Date.now();

            if (!isReaderActive) {
                isReaderActive = true;
                wasAtBottom = isAtBottom.current;
                scrollTopAtInput = box.scrollTop;
            }

            stopFollow();
        };
        const scheduleSettle = (): void => {
            cancelAnimationFrame(settleFrame);
            settleFrame = requestAnimationFrame(settleReaderInput);
        };
        const onWheel = (event: WheelEvent): void => {
            if (event.deltaY < 0) {
                beginReaderInput();
                scheduleSettle();
            }
        };
        const onKeyDown = (event: KeyboardEvent): void => {
            const target = event.target;

            if (target instanceof HTMLElement && (target.isContentEditable || ['INPUT', 'TEXTAREA', 'SELECT'].includes(target.tagName))) {
                return;
            }

            if (['ArrowUp', 'PageUp', 'Home'].includes(event.key) || (event.key === ' ' && event.shiftKey)) {
                beginReaderInput();
                scheduleSettle();
            }
        };
        const onTouchEnd = (): void => {
            lastReaderInputAt = Date.now();

            if (isReaderActive) {
                scheduleSettle();
            }
        };
        const onScroll = (): void => {
            // Growth never moves the scroll position up, so a move up is the reader even when content grew in the same frame.
            const hasMovedUp = box.scrollTop < lastScrollTop;
            lastScrollTop = box.scrollTop;

            // WebKit goes back to the top when the history takes the place of its skeleton. Nobody can have left a history that was not there yet.
            if (height === 0 && !isReaderActive) {
                return;
            }

            if ((box.scrollHeight !== pinnedHeight || isEasing) && !hasMovedUp) {
                return;
            }

            if (hasMovedUp && (isReaderActive || Date.now() - lastReaderInputAt < READER_SCROLL_WINDOW_MS)) {
                isDetached = true;
            }

            isAtBottom.current = distanceFromBottom() < (isDetached ? DETACHED_BOTTOM_PIXELS : NEAR_BOTTOM_PIXELS);

            if (isAtBottom.current) {
                isDetached = false;
            }

            if (isAtBottom.current) {
                setHasNew(false);
            }
        };
        const observer = new ResizeObserver(() => {
            const hasFooterGrown = (footerElement?.offsetHeight ?? 0) > footerHeight;
            const hasGrown = inner.offsetHeight > height || hasFooterGrown;
            // A footer that is let go takes its full height again, which is nothing new to read.
            const hasFooterNews = hasFooterGrown && box.dataset.footerPinned === wasFooterPinned;
            wasFooterPinned = box.dataset.footerPinned;
            // Content held back while its history loaded shows all at once: it opens at the bottom, without an ease down through it.
            const isFirstShown = height === 0 && inner.offsetHeight > 0;
            height = inner.offsetHeight;
            footerHeight = footerElement?.offsetHeight ?? 0;
            pinnedHeight = box.scrollHeight;

            if (!hasGrown) {
                if (!isAtBottom.current && distanceFromBottom() < DETACHED_BOTTOM_PIXELS) {
                    isAtBottom.current = true;
                    isDetached = false;
                    setHasNew(false);
                }

                return;
            }

            if (isFirstShown && isAtBottom.current) {
                stopFollow();
                toBottom();
                lastScrollTop = box.scrollTop;

                return;
            }

            const isHeld = isHolding();

            if (isHeld && isOpening) {
                openingUntil ??= Date.now() + FOLD_MS;
                isOpening = isFoldMoving() || Date.now() <= openingUntil;
            }

            if (isHeld && isOpening) {
                isAtBottom.current = isAtBottom.current && distanceFromBottom() < DETACHED_BOTTOM_PIXELS;
                isDetached = !isAtBottom.current;
                // A fold grows a few pixels at a time: it has opened once it takes the reader off the bottom.
                isOpening = isAtBottom.current;
            }

            if (isAtBottom.current && isHeld) {
                resumeAfterHold();
            }

            if (isAtBottom.current && !isHeld) {
                if (!isReaderActive) {
                    catchUp();
                }

                // A field the reader is typing in stays in view when its card grows above it.
                if (hasFooterGrown && footerElement?.contains(document.activeElement)) {
                    (document.activeElement as HTMLElement).scrollIntoView({ block: 'nearest' });
                }
            } else if (!isHeld && (!hasLatestKey.current || hasFooterNews)) {
                setHasNew(true);
            }
        });
        // The scroller shrinks when the composer grows; the newest message stays in view. A scroller that grows lowers
        // scrollTop by itself, which is not the reader moving up.
        const boxObserver = new ResizeObserver(() => {
            if (isAtBottom.current) {
                toBottom();
            }

            lastScrollTop = box.scrollTop;
        });

        // A reader who left the page while reading the newest message comes back to the newest message, whatever the
        // browser kept or moved meanwhile: a background tab, a phone resuming a tab, or Back served from the page cache.
        let wasAtBottomWhenHidden = false;
        const onVisibilityChange = (): void => {
            if (document.visibilityState === 'hidden') {
                wasAtBottomWhenHidden = isAtBottom.current;
            } else if (wasAtBottomWhenHidden) {
                setHasNew(false);
                reattach.current();
            }
        };

        let anchorTimer = 0;
        const onInteract = (event: MouseEvent): void => {
            holdUntil = Date.now() + INTERACT_HOLD_MS;
            isOpening = event.target instanceof Element && event.target.closest('[aria-expanded], summary') !== null;
            openingUntil = null;
            movingFold = null;

            // The browser keeps an element it picks in place while content changes size, which can be the one after the
            // row that opens; the row would then grow upwards, out of view.
            if (isOpening) {
                box.style.overflowAnchor = 'none';
                clearTimeout(anchorTimer);
                anchorTimer = window.setTimeout(() => (box.style.overflowAnchor = ''), FOLD_MS);
            }
        };

        const onFoldMotion = (event: TransitionEvent): void => {
            if (event.propertyName !== 'height') {
                return;
            }

            if (event.type === 'transitionrun') {
                movingFold = event.target;
            } else if (movingFold === event.target) {
                // The end is told before the observer sees the last pixels of the fold.
                setTimeout(() => (movingFold = null));
            }
        };

        observer.observe(inner);
        if (footerElement !== null) {
            observer.observe(footerElement);
        }
        boxObserver.observe(box);
        box.addEventListener('scroll', onScroll, { passive: true });
        box.addEventListener('wheel', onWheel, { passive: true });
        box.addEventListener('touchmove', beginReaderInput, { passive: true });
        box.addEventListener('touchend', onTouchEnd, { passive: true });
        box.addEventListener('touchcancel', onTouchEnd, { passive: true });
        box.addEventListener('keydown', onKeyDown);
        inner.addEventListener('click', onInteract);
        inner.addEventListener('transitionrun', onFoldMotion);
        inner.addEventListener('transitionend', onFoldMotion);
        inner.addEventListener('transitioncancel', onFoldMotion);
        document.addEventListener('visibilitychange', onVisibilityChange);
        window.addEventListener('pageshow', onVisibilityChange);

        return () => {
            document.removeEventListener('visibilitychange', onVisibilityChange);
            window.removeEventListener('pageshow', onVisibilityChange);
            stopFollow();
            clearTimeout(holdTimer);
            clearTimeout(anchorTimer);
            reattach.current = () => {};
            detach.current = () => {};
            finishFollow.current = () => {};
            observer.disconnect();
            boxObserver.disconnect();
            box.removeEventListener('scroll', onScroll);
            box.removeEventListener('wheel', onWheel);
            box.removeEventListener('touchmove', beginReaderInput);
            box.removeEventListener('touchend', onTouchEnd);
            box.removeEventListener('touchcancel', onTouchEnd);
            box.removeEventListener('keydown', onKeyDown);
            cancelAnimationFrame(settleFrame);
            inner.removeEventListener('click', onInteract);
            inner.removeEventListener('transitionrun', onFoldMotion);
            inner.removeEventListener('transitionend', onFoldMotion);
            inner.removeEventListener('transitioncancel', onFoldMotion);
        };
    // oxlint-disable-next-line react-hooks/exhaustive-deps -- where a thread opens is read once when it opens
    }, [threadId]);

    // Streaming ended: an eased follow in flight keeps going until it has caught up, so a block that ends never snaps the view.
    // Only a reader who prefers reduced motion has no easing to finish and lands on the bottom at once.
    useEffect(() => {
        if (!isStreaming && window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
            finishFollow.current();
        }
    }, [isStreaming]);

    useEffect(() => {
        if (latestKey === seenKey.current) {
            return;
        }

        seenKey.current = latestKey;

        if (!isAtBottom.current) {
            setHasNew(true);
        }
    }, [latestKey]);

    const jumpToNewest = useCallback(() => {
        isAtBottom.current = true;
        setHasNew(false);
        reattach.current();
    }, []);

    const leaveBottom = useCallback(() => detach.current(), []);

    return { scroller, content, footer, hasNew, jumpToNewest, leaveBottom };
}
