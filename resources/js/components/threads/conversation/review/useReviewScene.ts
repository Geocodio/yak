import { useEffect, useRef, useState, type RefObject } from 'react';
import { useMediaQuery } from '@/lib/useMediaQuery';
import { loadClip, MARKS } from './clips';
import type { Clip } from './reviewCard';
import type { PlayedClip } from './useReviewCards';

/** How long a clip may stand still, at its start or halfway, before the scene goes on without it. */
const STALL_MILLISECONDS = 1500;

/** A card that moves in the conversation mounts again; it does not play its clip a second time. */
const started = new WeakSet<PlayedClip>();

export type ReviewScene = {
    video: RefObject<HTMLVideoElement | null>;
    playing: Clip | null;
    /** The picture under the video, in place before it is needed. */
    still: Clip;
    isStillShown: boolean;
    isVideoShown: boolean;
    hasInk: boolean;
    isBarrierUp: boolean;
};

/** Plays the clips of a card one after the other. Without a clip, or when one cannot play, the scene is the still of the state. */
export function useReviewScene(isOpen: boolean, clip: PlayedClip | null): ReviewScene {
    const isReduced = useMediaQuery('(prefers-reduced-motion: reduce)');
    const video = useRef<HTMLVideoElement>(null);
    const [queue, setQueue] = useState<PlayedClip[]>(clip === null || started.has(clip) ? [] : [clip]);
    const [newest, setNewest] = useState(clip?.id ?? 0);
    const [shown, setShown] = useState<number | null>(null);
    const [marked, setMarked] = useState<number | null>(null);
    const [last, setLast] = useState<{ name: Clip; isOnVideo: boolean } | null>(null);

    if (clip !== null && clip.id > newest) {
        setNewest(clip.id);
        // A gate that was interrupted is over: only the stamp plays before the new clip.
        setQueue([...queue.filter((waiting) => waiting.name === 'stamp'), clip]);
    }

    // A pull request that is not ready any more opens no gate.
    const current = isReduced ? null : (queue.find(({ name }) => isOpen || name === 'stamp') ?? null);
    const currentId = current?.id ?? null;
    const name = current?.name ?? null;

    useEffect(() => {
        const element = video.current;

        if (current === null || currentId === null || name === null || element === null) {
            return;
        }

        started.add(current);

        let frame = 0;
        let before: number | null = null;
        let position = 0;
        let stalled = 0;
        let isOver = false;
        const finish = (isOnVideo: boolean) => {
            if (!isOver) {
                isOver = true;
                cancelAnimationFrame(frame);
                setLast({ name, isOnVideo });
                setQueue((waiting) => waiting.filter(({ id }) => id > currentId));
            }
        };
        // Frames run only in a visible tab, so a clip of a hidden tab starts, and waits, until the person is back.
        const step = (now: number) => {
            if (before === null) {
                loadClip(name).then(async (url) => {
                    if (!isOver) {
                        element.src = url;
                        await element.play();
                    }
                }).catch(() => finish(false));
            } else {
                stalled += Math.min(now - before, 100);
            }

            before = now;

            if (element.src !== '' && element.currentTime > 0 && element.currentTime !== position) {
                position = element.currentTime;
                stalled = 0;
                setShown(currentId);

                if (position >= MARKS[name]) {
                    setMarked(currentId);
                }
            }

            if (element.ended && position > 0) {
                finish(true);
            } else if (stalled > STALL_MILLISECONDS) {
                finish(false);
            } else if (!isOver) {
                frame = requestAnimationFrame(step);
            }
        };
        element.pause();
        element.removeAttribute('src');
        element.load();
        frame = requestAnimationFrame(step);

        return () => {
            if (!isOver) {
                // Cut short: its half-way picture must not stay.
                setLast(null);
            }

            isOver = true;
            cancelAnimationFrame(frame);
            element.pause();
        };
    }, [current, currentId, name]);

    const settled: Clip = isOpen ? (last?.name === 'only' ? 'only' : 'gate') : 'stamp';

    const isVideoShown = name === null ? last?.isOnVideo === true && last.name === settled : shown === currentId;

    return {
        video,
        playing: name,
        still: name === null ? settled : name === 'only' ? 'only' : 'stamp',
        // The stamp and the single gate start on an empty card; the gate starts on the last picture of the stamp.
        isStillShown: !isVideoShown && (name === null || name === 'gate'),
        isVideoShown,
        hasInk: name === 'stamp' ? marked === currentId : name === null ? settled !== 'only' : name === 'gate',
        isBarrierUp: isOpen && (name === null || (name !== 'stamp' && marked === currentId)),
    };
}
