import { CodeViewer } from '@/components/editor/CodeViewer';
import { useFileText } from '@/lib/useFileText';

/** The Markdown of a shared file as written, for the Source side of its Formatted and Source switch. */
export function MarkdownSource({ url, fileName }: { url: string; fileName: string }) {
    const { state, text } = useFileText(url);

    return (
        <div className="flex min-h-0 flex-1 flex-col bg-panel" data-testid="shared-file-source-view">
            {state === 'loading' && <p className="p-4 text-[12px] text-muted">Loading…</p>}
            {state === 'failed' && <p className="p-4 text-[12px] text-fail">The source could not be loaded. Try downloading the file instead.</p>}
            {state === 'ready' && <CodeViewer value={text} fileName={fileName} hasSearch />}
        </div>
    );
}
