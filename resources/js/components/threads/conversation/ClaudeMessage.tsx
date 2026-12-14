import { Tooltip, cn } from '@geocodio/console-ui';
import { ChevronDown, CircleStop, Info } from 'lucide-react';
import { useEffect, useMemo, useRef, useState, type ReactNode, type RefObject } from 'react';
import { Prose } from '@/components/Prose';
import { PersonChip } from '@/components/threads/people/PersonChip';
import { Timestamp } from './Timestamp';
import { RunSummaryCard } from '@/components/threads/conversation/RunSummaryCard';
import { WorkSummaryCard } from '@/components/threads/conversation/WorkSummaryCard';
import type { PersonRef } from '@/types/people';
import type { ConversationItem } from './conversationItem';
import { plainText, replyLine, splitReply } from './foldConversation';
import { FoldLine, LineTime } from './FoldLine';
import { pickHtml } from './streamedHtml';

type MessageProps = { item: ConversationItem; modelLabels?: Record<string, string>; requester?: PersonRef | null; showsModel?: boolean };

const WORDS_PER_MINUTE = 220;

/**
 * A reply of Yak, whole or folded. An older reply the person has read is one line; the newest one shows its conclusion
 * and "Show all". Opening and folding keeps the keyboard on the control, and folding from the end of a long reply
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

    if (item.fold === 'line' && !isOpen) {
        return (
            <div ref={box} id={`message-${item.key}`} className="min-w-0 rounded-[10px] @min-[34rem]:ml-9" data-testid="thread-folded-reply">
                <FoldLine ref={control} isOpen={false} onToggle={toggle} icon={<img src="/mascot-avatar.png" alt="Yak" className="size-5 shrink-0 rounded-pill" />} meta={item.at && <LineTime at={item.at} />}>
                    {replyLine(item)}
                </FoldLine>
            </div>
        );
    }

    if (item.fold === 'line') {
        return (
            <Message
                {...props}
                box={box}
                headerEnd={
                    <button ref={control} type="button" aria-expanded aria-label="Fold this reply to one line" onClick={toggle} className="ml-auto grid size-7 cursor-pointer place-items-center rounded-[7px] text-faint hover:bg-panel-2 hover:text-body" data-testid="thread-reply-fold">
                        <ChevronDown size={14} aria-hidden />
                    </button>
                }
            />
        );
    }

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
function Message({ item, modelLabels = {}, requester = null, showsModel = true, html: shownHtml, box, headerEnd, children }: MessageProps & { html?: string; box: RefObject<HTMLDivElement | null>; headerEnd?: ReactNode; children?: ReactNode }) {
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

    return (
        <div ref={box} id={`message-${item.key}`} className={cn('flex gap-3 rounded-[10px]', entersStreaming && 'row-enter')} data-testid="thread-claude-message" aria-busy={item.streaming === true ? true : undefined}>
            <img src="/mascot-avatar.png" alt="" className="mt-0.5 h-6 w-6 shrink-0 rounded-pill" />
            <div className="min-w-0 flex-1">
                <div className="flex flex-wrap items-center gap-x-2 gap-y-1 text-[12px] font-medium text-body">
                    <a href={`#message-${item.key}`} className="flex items-center gap-2 hover:underline" data-testid="thread-message-link">
                        Yak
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
                    <Prose html={html ?? ''} className={cn('mt-1', item.kind === 'thinking' && 'text-muted italic', shownHtml !== undefined && 'line-clamp-12')} />
                ) : (
                    <p className={cn('mt-1 text-[13px] leading-relaxed whitespace-pre-wrap wrap-break-word', item.kind === 'thinking' && 'text-muted italic')}>{item.text}</p>
                )}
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
