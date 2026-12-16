import { ArrowRight, FileText } from 'lucide-react';
import { useOpenPreviewPage } from './OpenPreviewPageContext';

/** The pages of the running app a reply links: one card, or a row of chips for several. */
export function PreviewPageCards({ paths }: { paths: string[] }) {
    const openPage = useOpenPreviewPage();

    if (openPage === null || paths.length === 0) {
        return null;
    }

    if (paths.length === 1) {
        return (
            <button
                type="button"
                onClick={() => openPage(paths[0])}
                className="mt-2 flex w-full max-w-[380px] cursor-pointer items-center gap-3 rounded-[10px] border border-hair bg-panel px-3 py-2.5 text-left transition-colors duration-150 hover:bg-panel-2 motion-reduce:transition-none"
                data-testid="preview-page-card"
            >
                <span className="flex size-8 shrink-0 items-center justify-center rounded-[8px] bg-panel-2 text-muted">
                    <FileText size={16} aria-hidden />
                </span>
                <span className="min-w-0 flex-1 truncate font-mono text-[12.5px] text-body">{paths[0]}</span>
                <span className="flex shrink-0 items-center gap-1 text-[12px] text-accent-text">
                    Open in Preview
                    <ArrowRight size={13} aria-hidden />
                </span>
            </button>
        );
    }

    return (
        <div className="mt-2 flex flex-wrap gap-2" data-testid="preview-page-cards">
            {paths.map((path) => (
                <button
                    key={path}
                    type="button"
                    onClick={() => openPage(path)}
                    aria-label={`Open ${path} in Preview`}
                    className="flex max-w-full cursor-pointer items-center gap-2 rounded-pill border border-hair bg-panel px-2.5 py-1 font-mono text-[12px] text-body transition-colors duration-150 hover:bg-panel-2 motion-reduce:transition-none"
                    data-testid="preview-page-card"
                >
                    <FileText size={13} className="shrink-0 text-muted" aria-hidden />
                    <span className="truncate">{path}</span>
                </button>
            ))}
        </div>
    );
}
