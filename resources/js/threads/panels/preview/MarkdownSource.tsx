import { useEffect, useState } from 'react';
import { CodeViewer } from '@/components/editor/CodeViewer';

/** The Markdown of a shared file as written, for the Source side of its Formatted and Source switch. */
export function MarkdownSource({ url, fileName }: { url: string; fileName: string }) {
    const [text, setText] = useState<string | 'loading' | 'error'>('loading');

    useEffect(() => {
        const controller = new AbortController();
        setText('loading');

        fetch(url, { signal: controller.signal })
            .then((response) => (response.ok ? response.text() : Promise.reject(new Error(String(response.status)))))
            .then(setText)
            .catch((error: unknown) => {
                if (!(error instanceof DOMException && error.name === 'AbortError')) {
                    setText('error');
                }
            });

        return () => controller.abort();
    }, [url]);

    return (
        <div className="flex min-h-0 flex-1 flex-col bg-panel" data-testid="shared-file-source-view">
            {text === 'loading' && <p className="p-4 text-[12px] text-muted">Loading…</p>}
            {text === 'error' && <p className="p-4 text-[12px] text-fail">The source could not be loaded. Try downloading the file instead.</p>}
            {text !== 'loading' && text !== 'error' && <CodeViewer value={text} fileName={fileName} hasSearch />}
        </div>
    );
}
