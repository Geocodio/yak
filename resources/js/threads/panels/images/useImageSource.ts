import { useEffect, useState } from 'react';

export type ImageSource =
    | { kind: 'loading' }
    | { kind: 'ready'; src: string; bytes: number }
    | { kind: 'too_large'; size: number }
    | { kind: 'waking' }
    | { kind: 'missing' }
    | { kind: 'error' };

const WAKING_RETRY_MILLISECONDS = 3000;

/** Loads an image from the server as a blob, so a too-large or waking answer shows as a state and not as a broken picture. A null address loads nothing. */
export function useImageSource(url: string | null): ImageSource | null {
    const [source, setSource] = useState<{ url: string; value: ImageSource } | null>(null);

    useEffect(() => {
        if (url === null) {
            return;
        }

        let isCurrent = true;
        let objectUrl: string | null = null;
        let retry: ReturnType<typeof setTimeout> | null = null;
        const settle = (value: ImageSource) => isCurrent && setSource({ url, value });

        const load = async () => {
            try {
                const response = await fetch(url, { headers: { Accept: 'image/*, application/json' } });

                if (response.status === 404) {
                    return settle({ kind: 'missing' });
                }

                if (response.headers.get('content-type')?.includes('application/json')) {
                    const body = await response.json();

                    if (body.state === 'too_large') {
                        return settle({ kind: 'too_large', size: body.size });
                    }

                    if (body.state === 'waking') {
                        retry = setTimeout(load, WAKING_RETRY_MILLISECONDS);

                        return settle({ kind: 'waking' });
                    }

                    return settle({ kind: 'error' });
                }

                if (!response.ok) {
                    return settle({ kind: 'error' });
                }

                const blob = await response.blob();
                objectUrl = URL.createObjectURL(blob);
                settle({ kind: 'ready', src: objectUrl, bytes: blob.size });
            } catch {
                settle({ kind: 'error' });
            }
        };

        void load();

        return () => {
            isCurrent = false;
            if (retry !== null) {
                clearTimeout(retry);
            }
            if (objectUrl !== null) {
                URL.revokeObjectURL(objectUrl);
            }
        };
    }, [url]);

    if (url === null) {
        return null;
    }

    return source?.url === url ? source.value : { kind: 'loading' };
}
