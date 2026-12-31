import { cn } from '@geocodio/console-ui';
import { Check, ChevronRight, CircleAlert, CircleHelp, FileText, Loader2, Minus } from 'lucide-react';
import { useState, type ReactNode } from 'react';
import { Fold } from '@/components/Fold';
import { RichTooltip, TipTitle } from '@/components/RichTooltip';
import { codeParts } from '@/components/threads/reviews/reviewWords';
import { show as diffFile } from '@/routes/threads/diff/files';
import type { ThreadDiffFilePatch, ThreadDiffSummary } from '@/types/thread-changes';
import { useJson } from '../useJson';
import { excerptFromPatch, type Mark } from './reviewTab';

/** A small help icon whose tooltip holds the technical detail: an error code, a cause, a time. */
export function HelpTip({ title, text, testId }: { title: string; text: ReactNode; testId?: string }) {
    return (
        <RichTooltip
            content={
                <>
                    <TipTitle>{title}</TipTitle>
                    {text}
                </>
            }
        >
            <button type="button" aria-label={`More about this: ${title}`} className="inline-grid size-5 shrink-0 cursor-help place-items-center rounded-[4px] align-middle text-faint hover:bg-panel-2 hover:text-body focus-visible:outline-2 focus-visible:outline-accent" data-testid={testId}>
                <CircleHelp size={12} aria-hidden />
            </button>
        </RichTooltip>
    );
}

/** One line that says an action failed, keeps what the person did, and offers the way out. */
export function ErrorLine({ children, tip, actions, testId }: { children: ReactNode; tip?: { title: string; text: string } | null; actions?: ReactNode; testId: string }) {
    return (
        <div role="alert" className="flex min-h-8 flex-wrap items-center gap-2 py-1 text-[12.5px] leading-[18px] text-body" data-testid={testId}>
            <CircleAlert size={12} aria-hidden className="shrink-0 text-fail" />
            <span className="min-w-0">{children}</span>
            {tip !== undefined && tip !== null && <HelpTip title={tip.title} text={tip.text} />}
            {actions}
        </div>
    );
}

/** The server's own reason in a refused request that came back as JSON. */
function refusalIn({ status, data }: { status: number; data?: unknown }): string | null {
    if (status !== 422) {
        return null;
    }

    try {
        const { message } = (typeof data === 'string' ? JSON.parse(data) : data) as { message?: unknown };

        return typeof message === 'string' ? message : null;
    } catch {
        return null;
    }
}

/** Visit callbacks that turn any failure into one short reason for an `ErrorLine`, instead of the page's error dialog. */
export function failureOptions(onFail: (reason: { title: string; text: string }) => void) {
    return {
        onError: (errors: Record<string, string>) => onFail({ title: 'Not accepted', text: Object.values(errors)[0] ?? 'The server refused it.' }),
        onNetworkError: () => {
            onFail({ title: 'Network error', text: 'The server could not be reached. Nothing changed.' });

            return false;
        },
        onHttpException: (response: { status: number; data?: unknown }) => {
            onFail({ title: `Server error ${response.status}`, text: refusalIn(response) ?? 'Nothing changed on the pull request.' });

            return false;
        },
    };
}

/** The one mark of an item, in a fixed 16px column and the colour of the text around it: a dot, a ring, a spinner, a check or a dash. */
export function StatusMark({ mark }: { mark: Mark }) {
    const shown = {
        dot: <span className="block size-2 rounded-pill bg-current" />,
        ring: <span className="block size-[11px] rounded-pill border-[1.5px] border-current" />,
        spin: <Loader2 size={14} className="animate-spin motion-reduce:animate-none" />,
        check: <Check size={14} />,
        dash: <Minus size={14} />,
    }[mark];

    return (
        <span className="inline-grid size-4 shrink-0 place-items-center" aria-hidden data-mark={mark}>
            {shown}
        </span>
    );
}

/** The words of an item, with its inline code in the monospace font. */
export function Sentence({ text }: { text: string }) {
    return (
        <>
            {codeParts(text).map((part, index) =>
                part.isCode ? (
                    <code key={index} className="rounded bg-panel-2 px-1 font-mono text-[0.9em]">
                        {part.text}
                    </code>
                ) : (
                    <span key={index}>{part.text}</span>
                ),
            )}
        </>
    );
}

/** A collapsed section with a one-line summary beside its name, so a person knows what is inside before opening it. */
export function Disclosure({ label, aux, children, isOpenAtFirst = false, testId }: { label: string; aux?: ReactNode; children: ReactNode; isOpenAtFirst?: boolean; testId: string }) {
    const [isOpen, setIsOpen] = useState(isOpenAtFirst);

    return (
        <div className="mt-4 border-t border-hair [&+&]:mt-0" data-testid={testId}>
            <div className="flex h-10 items-center gap-2">
                <button type="button" aria-expanded={isOpen} onClick={() => setIsOpen((open) => !open)} className="group grid h-full min-w-0 flex-1 cursor-pointer grid-cols-[16px_1fr] items-center gap-x-2 text-left text-[13.5px] text-body" data-testid={`${testId}-toggle`}>
                    <ChevronRight size={12} aria-hidden className={cn('text-muted transition-transform motion-reduce:transition-none', isOpen && 'rotate-90')} />
                    <span className="group-hover:underline group-hover:decoration-hair-strong group-hover:underline-offset-[3px]">{label}</span>
                </button>
                {aux !== undefined && <span className="text-[12.5px] whitespace-nowrap text-muted">{aux}</span>}
            </div>
            <Fold isOpen={isOpen}>
                <div className="pb-4 pl-6">{children}</div>
            </Fold>
        </div>
    );
}

/**
 * A few lines of the code an item points at, from the thread's stored diff. Nothing shows when the file is not in the
 * thread's changes or the line is outside the diff.
 */
export function CodeExcerpt({ threadId, diff, repo, file, line, testId, onOpenFile, isWaking = false }: { threadId: string; diff: ThreadDiffSummary | null; repo: string; file: string; line: number; testId: string; onOpenFile?: () => void; /** The sandbox is starting: only "Open in Files" waits for it. */ isWaking?: boolean }) {
    const diffFile_ = diff?.files.find((candidate) => candidate.path === file && (candidate.repo === repo || diff.repositories.length < 2)) ?? null;
    const { data } = useJson<ThreadDiffFilePatch>(diffFile.url({ thread: threadId, file: diffFile_?.id ?? 0 }), diffFile_ !== null);
    const lines = excerptFromPatch(data?.patch ?? null, line);

    if (lines === null) {
        return null;
    }

    return (
        <div className="mt-4 overflow-hidden rounded-card border border-hair bg-app font-mono text-[11.5px] leading-5" data-testid={testId}>
            <div className="flex h-8 items-center gap-2 border-b border-hair bg-panel px-3 font-sans text-[11.5px] text-muted">
                <FileText size={12} aria-hidden />
                <span className="min-w-0 truncate font-mono">{file}</span>
                {onOpenFile !== undefined && isWaking && (
                    <span role="status" className="ml-auto inline-flex items-center gap-1.5 whitespace-nowrap" data-testid={`${testId}-waking`}>
                        <Loader2 size={12} aria-hidden className="animate-spin motion-reduce:animate-none" />
                        Waking…
                    </span>
                )}
                {onOpenFile !== undefined && !isWaking && (
                    <button type="button" onClick={onOpenFile} className="ml-auto cursor-pointer whitespace-nowrap text-accent-text hover:underline" data-testid={`${testId}-open-files`}>
                        Open in Files
                    </button>
                )}
            </div>
            {lines.map((entry) => (
                <div key={entry.number} className={cn('flex whitespace-pre', entry.number === line && 'bg-warn-soft')}>
                    <span className={cn('w-10 shrink-0 pr-3 text-right select-none', entry.number === line ? 'font-semibold text-warn' : 'text-faint')}>{entry.number}</span>
                    <span className="min-w-0 flex-1 overflow-hidden pr-3 text-ellipsis">{entry.text || ' '}</span>
                </div>
            ))}
        </div>
    );
}
