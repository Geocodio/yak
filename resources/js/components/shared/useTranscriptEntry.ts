import { useEffect, useRef } from 'react';
import type { TranscriptEntry } from '@/types/tasks';

const TRANSCRIPT_CACHE_LIMIT = 50;

/**
 * Caches the last TRANSCRIPT_CACHE_LIMIT entries the log sends, so stepping
 * back to one recently seen shows it as it was. A tool call still running is
 * the one exception: its output arrives after the row does, so the live
 * entry shows until output exists. A run/attempt switch (`runKey`
 * changing) invalidates every cached entry -- they belong to a different
 * transcript. Shared by the desktop transcript overlay and the phone log
 * entry sheet.
 */
export function useTranscriptEntry({
    selectedLogId,
    entry,
    runKey,
}: {
    selectedLogId: number | null;
    entry: TranscriptEntry | null | undefined;
    runKey: string;
}): TranscriptEntry | undefined {
    const cacheRef = useRef(new Map<number, TranscriptEntry>());
    const runKeyRef = useRef(runKey);

    useEffect(() => {
        if (runKeyRef.current !== runKey) {
            runKeyRef.current = runKey;
            cacheRef.current.clear();
        }
    }, [runKey]);

    useEffect(() => {
        if (entry?.id != null && !(entry.kind === 'tool' && entry.output === null)) {
            const cache = cacheRef.current;
            cache.set(entry.id, entry);
            if (cache.size > TRANSCRIPT_CACHE_LIMIT) {
                // A Map iterates in insertion order, so the first key is the oldest.
                cache.delete(cache.keys().next().value as number);
            }
        }
    }, [entry]);

    return selectedLogId === null ? undefined : (cacheRef.current.get(selectedLogId) ?? (entry?.id === selectedLogId ? entry : undefined));
}
