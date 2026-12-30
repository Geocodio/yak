import { Tooltip, cn } from '@geocodio/console-ui';
import { ChevronDown, CircleStop, Info } from 'lucide-react';
import { useEffect, useMemo, useRef, useState, type MouseEvent, type ReactNode, type RefObject } from 'react';
import { Prose } from '@/components/Prose';
import { PersonChip } from '@/components/threads/people/PersonChip';
import { Timestamp } from './Timestamp';
import { RunSummaryCard } from '@/components/threads/conversation/RunSummaryCard';
import { WorkSummaryCard } from '@/components/threads/conversation/WorkSummaryCard';
import type { PersonRef } from '@/types/people';
import type { ConversationItem } from './conversationItem';
import { plainText, splitReply } from './foldConversation';
import { pickHtml } from './streamedHtml';
import { useOpenPreviewPage } from '@/threads/panels/preview/OpenPreviewPageContext';
import { PreviewPageCards } from '@/threads/panels/preview/PreviewPageCards';
import { previewPaths } from '@/threads/panels/preview/previewLinks';

/** Who wrote the words when it is not Yak itself, such as a subagent; `note` follows the name. */
export type MessageAuthor = { name: string; avatar?: ReactNode; note?: string };

type MessageProps = { author?: MessageAuthor; item: ConversationItem; modelLabels?: Record<string, string>; requester?: PersonRef | null; showsModel?: boolean };

const WORDS_PER_MINUTE = 220;

/**
 * A reply of Yak, whole or folded. A long reply the person has read shows its conclusion and "Show all". Opening and folding keeps the keyboard on the control, and folding from the end of a long reply
 * brings its beginning back into view.
 */
export function ClaudeMessage({ onToggle, ...props }: MessageProps & { onToggle?: () => void }) {
    const { item } = props;
    const box = useRef<HTMLDivElement>(null);
    const control = useRef<HTMLButtonElement>(null);
    const wasToggled = useRef(false);
    const isOpen = item.isOpen === true;
    useEffect(() => {
        if (wasToggled.current) {
            wasToggled.current = false;
            control.current?.focus({ preventScroll: true });

            if (!isOpen) {
                box.current?.scrollIntoView({ block: 'nearest' });
            }
        }
    }, [isOpen]);
    const toggle = () => {
        wasToggled.current = true;
        onToggle?.();
    };
    const conclusion = useMemo(() => (item.fold === 'conclusion' && !item.summary && !item.workSummary && item.html ? splitReply(item.html) : null), [item.fold, item.summary, item.workSummary, item.html]);

    if (conclusion === null) {
        return <Message {...props} box={box} />;
    }

    const minutes = Math.max(1, Math.round(plainText(conclusion.rest).split(' ').length / WORDS_PER_MINUTE));

    return (
        <Message {...props} box={box} html={isOpen ? undefined : conclusion.conclusion}>
            <button ref={control} type="button" aria-expanded={isOpen} onClick={toggle} className="-ml-2 mt-1.5 flex cursor-pointer items-center gap-1.5 rounded-[7px] px-2 py-1 text-[13px] text-muted transition-colors duration-150 hover:bg-panel-2 hover:text-body max-sm:min-h-10 motion-reduce:transition-none" data-testid="thread-reply-more">
                <ChevronDown size={14} className={cn('transition-transform duration-150 motion-reduce:transition-none', isOpen && 'rotate-180')} aria-hidden />
                {isOpen ? 'Show less' : 'Show all'}
                {!isOpen && <span className="text-faint">{minutes} min read</span>}
            </button>
        </Message>
    );
}

/** The message itself: who, when, and the words. `html` replaces the words while a reply shows only its conclusion. */
function Message({ author, item, modelLabels = {}, requester = null, showsModel = true, html: shownHtml, box, headerEnd, children }: MessageProps & { html?: string; box: RefObject<HTMLDivElement | null>; headerEnd?: ReactNode; children?: ReactNode }) {
    // A row that mounts as streaming slides in once; the final item keeps its key, so the row stays mounted.
    const [entersStreaming] = useState(() => item.streaming === true);
    const lastStreamedHtml = useRef<string | null>(null);
    const streamedHtml = item.streaming === true && item.kind === 'text' ? (item.html ?? '') : null;
    useEffect(() => {
        if (streamedHtml !== null) {
            lastStreamedHtml.current = streamedHtml;
        }
    }, [streamedHtml]);
    const html = shownHtml ?? streamedHtml ?? (item.html ? pickHtml(lastStreamedHtml.current, item.html) : item.html);
    const openPreviewPage = useOpenPreviewPage();
    const pagePaths = useMemo(() => (item.kind === 'text' && streamedHtml === null && item.html ? previewPaths(item.html) : []), [item.kind, item.html, streamedHtml]);
    /** A `preview:` link in the words opens Preview too; the browser cannot follow that scheme. */
    const openPreviewLink = (event: MouseEvent<HTMLDivElement>) => {
        const link = (event.target as HTMLElement).closest('a[href^="preview:/"]');

        if (link !== null && openPreviewPage !== null) {
            event.preventDefault();
            openPreviewPage(decodeURI(link.getAttribute('href')!.slice('preview:'.length)));
        }
    };

    return (
        <div ref={box} id={`message-${item.key}`} className={cn('flex gap-3 rounded-[10px]', entersStreaming && 'row-enter')} data-testid="thread-claude-message" aria-busy={item.streaming === true ? true : undefined}>
            {author?.avatar ?? <img src="/mascot-avatar.png" alt="" className="mt-0.5 h-6 w-6 shrink-0 rounded-pill" />}
            <div className="min-w-0 flex-1">
                <div className="flex flex-wrap items-center gap-x-2 gap-y-1 text-[12px] font-medium text-body">
                    <a href={`#message-${item.key}`} className="flex items-center gap-2 hover:underline" data-testid="thread-message-link">
                        {author?.name ?? 'Yak'}
                        {author?.note !== undefined && <span className="font-normal text-faint">{author.note}</span>}
                        {item.at && <Timestamp at={item.at} className="cursor-pointer font-normal text-faint" />}
                    </a>
                    {requester && <PersonChip person={requester} label="for" />}
                    {showsModel && item.model && (
                        <span className="rounded-pill bg-panel-2 px-1.5 py-px font-mono text-[10px] font-normal text-muted" data-testid="thread-model-chip">
                            {modelLabels[item.model] ?? item.model}
                        </span>
                    )}
                    {headerEnd}
                </div>
                {/* A streaming text block always renders as Prose, so it never shows raw Markdown at a smaller size first. */}
                {item.summary && streamedHtml === null ? (
                    <RunSummaryCard summary={item.summary} />
                ) : item.workSummary && streamedHtml === null ? (
                    <WorkSummaryCard summary={item.workSummary} />
                ) : html || streamedHtml !== null ? (
                    <div onClick={openPreviewLink}>
                        <Prose html={html ?? ''} isStreaming={item.streaming === true} className={cn('mt-1', item.kind === 'thinking' && 'text-muted italic', shownHtml !== undefined && 'line-clamp-12')} />
                    </div>
                ) : (
                    <p className={cn('mt-1 text-[13px] leading-relaxed whitespace-pre-wrap wrap-break-word', item.kind === 'thinking' && 'text-muted italic')}>{item.text}</p>
                )}
                <PreviewPageCards paths={pagePaths} />
                {item.cutOff && <CutOffMarker reason={item.cutReason} />}
                {children}
            </div>
        </div>
    );
}

const RESTARTED_HINT = 'Yak’s session restarted before this reply finished. Ask Yak to continue if you need the rest.';

function CutOffMarker({ reason }: { reason?: ConversationItem['cutReason'] }) {
    if (reason === 'stopped') {
        return (
            <div className="mt-2 flex items-center gap-1.5 text-[12px] text-faint" data-testid="thread-cut-marker">
                <CircleStop className="size-3" aria-hidden />
                Reply stopped
            </div>
        );
    }

    return (
        <Tooltip label={RESTARTED_HINT} side="bottom" className="max-w-[260px]">
            <div className="mt-2 flex w-fit items-center gap-1.5 text-[12px] text-faint" tabIndex={0} data-testid="thread-cut-marker">
                <CircleStop className="size-3" aria-hidden />
                Reply cut off
                <Info className="size-3" aria-hidden />
            </div>
        </Tooltip>
    );
}
