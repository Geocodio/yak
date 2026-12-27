import { useEffect, useState } from 'react';

/** The text behind a file's address. Null as the address loads nothing. `reload` reads it again. */
export function useFileText(url: string | null): { state: 'loading' | 'failed' | 'ready'; text: string; reload: () => void } {
    const [read, setRead] = useState<{ url: string; state: 'failed' | 'ready'; text: string } | null>(null);
    const [attempt, setAttempt] = useState(0);

    useEffect(() => {
        if (url === null) {
            return;
        }

        const controller = new AbortController();
        setRead(null);

        fetch(url, { signal: controller.signal })
            .then((response) => (response.ok ? response.text() : Promise.reject(new Error(String(response.status)))))
            .then((text) => setRead({ url, state: 'ready', text }))
            .catch((error: unknown) => {
                if (!(error instanceof DOMException && error.name === 'AbortError')) {
                    setRead({ url, state: 'failed', text: '' });
                }
            });

        return () => controller.abort();
    }, [url, attempt]);

    // What was read for an earlier address is never shown for this one.
    const current = read?.url === url ? read : null;

    return { state: current?.state ?? 'loading', text: current?.text ?? '', reload: () => setAttempt((count) => count + 1) };
}
