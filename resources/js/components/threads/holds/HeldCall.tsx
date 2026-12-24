import { cn } from '@geocodio/console-ui';
import { Info } from 'lucide-react';
import { useLayoutEffect, useRef, useState } from 'react';
import type { StepHold } from '@/types/threads';

/**
 * A text of the step, whole. One longer than four lines, or a command wider than the card, is cut with Show all, which
 * opens the whole text in a box that scrolls.
 */
function CutText({ text, label, isCode, isWrapped, testId }: { text: string; label: string; isCode: boolean; isWrapped: boolean; testId: string }) {
    const code = useRef<HTMLElement>(null);
    const [isOpen, setIsOpen] = useState(false);
    const [isLong, setIsLong] = useState(false);
    const Tag = isCode ? 'code' : 'span';

    useLayoutEffect(() => {
        const node = code.current;

        if (node === null || isOpen) {
            return;
        }

        const measure = () => setIsLong(node.scrollWidth > node.clientWidth + 1 || node.scrollHeight > node.clientHeight + 1);
        measure();
        const observer = new ResizeObserver(measure);
        observer.observe(node);

        return () => observer.disconnect();
    }, [text, isOpen]);

    return (
        <div className="flex min-w-0 flex-1 items-start gap-2">
            <Tag
                ref={code}
                tabIndex={isOpen ? 0 : undefined}
                role={isOpen ? 'region' : undefined}
                aria-label={isOpen ? `Full ${label}` : undefined}
                className={cn('block min-w-0 flex-1 leading-[18px] text-body', isCode ? 'font-mono text-[12px]' : 'text-[12.5px]', isOpen ? 'max-h-80 overflow-auto' : 'max-h-[72px] overflow-hidden', isOpen || isWrapped ? 'wrap-anywhere whitespace-pre-wrap' : 'text-ellipsis whitespace-pre')}
                data-testid={testId}
            >
                {text}
            </Tag>
            {(isLong || isOpen) && (
                <button type="button" onClick={() => setIsOpen(!isOpen)} aria-expanded={isOpen} className="shrink-0 cursor-pointer rounded-[3px] text-[12px] leading-[18px] text-accent-text hover:underline hover:underline-offset-[3px]" data-testid={`${testId}-toggle`}>
                    {isOpen ? 'Show less' : 'Show all'}
                </button>
            )}
        </div>
    );
}

/** Exactly the step a person approves: a shell command as code, or every input of another tool by name. */
export function HeldCall({ hold, className }: { hold: StepHold; className?: string }) {
    const box = cn('rounded-control bg-panel-2 px-2.5 py-[7px]', className);

    if (hold.command !== null) {
        return (
            <div className={cn('flex', box)} data-testid="held-step-command">
                <CutText text={hold.command} label="command" isCode isWrapped={false} testId="held-step-command-text" />
            </div>
        );
    }

    if (hold.inputs.length === 0) {
        return (
            <p className="m-0 text-[12.5px] leading-[18px] text-muted" data-testid="held-step-no-inputs">
                This step has no input.
            </p>
        );
    }

    return (
        <dl className={cn('m-0 grid grid-cols-[fit-content(40%)_minmax(0,1fr)] gap-x-3 gap-y-1 text-[12.5px] leading-[18px]', box)} data-testid="held-step-inputs">
            {hold.inputs.map((input, index) => (
                // Counted from the end: naming the step puts a Tool line in front, and an open input must stay open.
                <div key={index - hold.inputs.length} className="contents">
                    <dt className="wrap-anywhere text-muted">{input.label}</dt>
                    <dd className="m-0 flex min-w-0">
                        <CutText text={input.value} label={input.label} isCode={input.isCode} isWrapped testId="held-step-input" />
                    </dd>
                </div>
            ))}
        </dl>
    );
}

/** Why the step was stopped, when the check said so. */
export function HoldReason({ hold }: { hold: StepHold }) {
    return hold.reason === null ? null : (
        <p className="mt-2.5 flex items-start gap-1.5 text-[12.5px] leading-[18px] text-muted" data-testid="held-step-reason">
            <Info size={13} className="mt-0.5 shrink-0" aria-hidden />
            <span>
                {hold.kind === 'blocked' ? 'Why it was blocked' : 'Why it was held'}: {hold.reason}
            </span>
        </p>
    );
}
