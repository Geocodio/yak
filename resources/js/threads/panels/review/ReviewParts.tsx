import { cn } from '@geocodio/console-ui';
import { Check, ChevronRight, CircleAlert, CircleHelp, CircleMinus, FileText, Loader2, TriangleAlert } from 'lucide-react';
import { useState, type ReactNode } from 'react';
import { RichTooltip, TipTitle } from '@/components/RichTooltip';
import { codeParts } from '@/components/threads/reviews/reviewWords';
import { show as diffFile } from '@/routes/threads/diff/files';
import type { ThreadDiffFilePatch, ThreadDiffSummary } from '@/types/thread-changes';
import { useJson } from '../useJson';
import { excerptFromPatch, type Mark, type Tone } from './reviewTab';

export const TONE_TEXT: Record<Tone, string> = { accent: 'text-accent-text', info: 'text-info', ok: 'text-ok', warn: 'text-warn', fail: 'text-fail', muted: 'text-muted' };
export const TONE_DOT: Record<Tone, string> = { accent: 'bg-accent', info: 'bg-info', ok: 'bg-ok', warn: 'bg-warn', fail: 'bg-fail', muted: 'bg-hair-strong' };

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

/** Visit callbacks that turn any failure into one short reason for an `ErrorLine`, instead of the page's error dialog. */
export function failureOptions(onFail: (reason: { title: string; text: string }) => void) {
    return {
        onError: (errors: Record<string, string>) => onFail({ title: 'Not accepted', text: Object.values(errors)[0] ?? 'The server refused it.' }),
        onNetworkError: () => {
            onFail({ title: 'Network error', text: 'The server could not be reached. Nothing changed.' });

            return false;
        },
        onHttpException: (response: { status: number }) => {
            onFail({ title: `Server error ${response.status}`, text: 'Nothing changed on the pull request.' });

            return false;
        },
    };
}

/** The one status mark of an item, in a fixed 16px column: a dot, a ring, a check, a dash or a warning. */
export function StatusMark({ mark, label }: { mark: Mark; label?: string }) {
    const shown = (() => {
        switch (mark) {
            case 'decide':
                return <span className="block size-2 rounded-pill bg-accent" />;
            case 'idle':
                return <span className="block size-2 rounded-pill bg-hair-strong" />;
            case 'ring':
                return <span className="block size-2 rounded-pill border-[1.5px] border-info" />;
            case 'check':
                return <Check size={12} strokeWidth={2.5} className="text-ok" />;
            case 'dash':
                return <CircleMinus size={12} className="text-faint" />;
            case 'warn':
                return <TriangleAlert size={12} className="text-warn" />;
        }
    })();

    return (
        <span className="inline-grid size-4 shrink-0 place-items-center" aria-hidden={label === undefined} aria-label={label} role={label === undefined ? undefined : 'img'} data-mark={mark}>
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
            {isOpen && <div className="pb-4 pl-6">{children}</div>}
        </div>
    );
}

/** One quiet status line with a mark: what is true of the item now, and a second line of why. */
export function StatusLine({ mark, title, detail, testId }: { mark: Mark | 'check'; title: ReactNode; detail?: ReactNode; testId: string }) {
    return (
        <div className="mt-4 grid grid-cols-[16px_1fr] gap-x-2 text-[13.5px] leading-5" data-testid={testId}>
            <span className="grid h-5 place-items-center">
                <StatusMark mark={mark} />
            </span>
            <span className="text-body">{title}</span>
            {detail !== undefined && detail !== null && detail !== '' && <span className="col-start-2 text-[12.5px] leading-[18px] text-muted">{detail}</span>}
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
