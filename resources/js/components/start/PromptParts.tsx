import { cn } from '@geocodio/console-ui';
import { ArrowUp, Loader2, type LucideIcon } from 'lucide-react';
import type { ComponentProps, ReactNode } from 'react';

/** The card of every prompt box: the raised edge and shadow around the text, the toolbar and the strips. */
export const PROMPT_CARD = 'rounded-2xl border border-hair shadow-[var(--composer-shadow)]';

/** The keys that send a prompt; hidden where there is no keyboard. */
export function PromptKeys() {
    return (
        <span className="hidden gap-[3px] sm:pointer-fine:inline-flex" aria-hidden="true">
            {['⌘', '↵'].map((key) => (
                <kbd key={key} className="inline-grid h-5 min-w-5 place-items-center rounded-md border border-b-2 border-hair bg-app px-[5px] font-sans text-[11px] font-medium leading-none text-muted">
                    {key}
                </kbd>
            ))}
        </span>
    );
}

/** The button that sends a prompt. While it works it keeps its colour and shows a spinner. A wide one fills the bottom of a sheet. */
export function PromptButton({ isBusy, isWide = false, disabled, children, ...props }: { isBusy: boolean; isWide?: boolean; children: ReactNode } & Omit<ComponentProps<'button'>, 'type' | 'className'>) {
    return (
        <button
            type="button"
            disabled={disabled}
            aria-busy={isBusy || undefined}
            className={cn(
                'inline-flex h-[34px] items-center gap-1.5 whitespace-nowrap rounded-[10px] pl-[11px] pr-[13px] text-[13px] font-semibold tracking-[-0.005em] transition-[transform,filter,background-color] duration-150 motion-reduce:transition-none max-sm:h-10',
                isWide && 'h-11 w-full justify-center rounded-[12px] text-[14px] max-sm:h-11',
                disabled && !isBusy
                    ? 'cursor-not-allowed bg-hair text-faint'
                    : 'bg-accent text-accent-ink shadow-[inset_0_1px_0_rgba(255,255,255,0.18),0_1px_2px_rgba(0,0,0,0.16)] hover:brightness-[1.07] active:translate-y-px active:scale-[0.98] active:brightness-95 disabled:cursor-progress',
            )}
            {...props}
        >
            {isBusy ? <Loader2 size={15} className="animate-spin motion-reduce:animate-none" aria-hidden="true" /> : <ArrowUp size={15} aria-hidden="true" />}
            {children}
        </button>
    );
}

/** A row of example requests under a prompt box; a click writes the example into it. */
export function PromptExamples<Example extends { icon: LucideIcon; text: string }>({ examples, onPick, testId }: { examples: Example[]; onPick: (example: Example) => void; testId?: string }) {
    return (
        <div className="flex w-full flex-col items-center">
            <p className="start-glow mt-[22px] text-[11px] font-semibold uppercase tracking-[0.06em] text-faint">Or start from an example</p>
            <div className="mt-2.5 flex flex-wrap justify-center gap-2" role="group" aria-label="Example requests" data-testid={testId}>
                {examples.map((example) => (
                    <button
                        key={example.text}
                        type="button"
                        onClick={() => onPick(example)}
                        className={cn(
                            'inline-flex min-h-9 cursor-pointer items-center gap-2 rounded-[10px] border border-hair bg-panel py-1.5 pl-2.5 pr-[13px] text-left text-[13px] font-medium text-body max-sm:min-h-10',
                            'shadow-[0_1px_0_rgba(26,26,31,0.04),0_1px_2px_rgba(26,26,31,0.06)] transition-[transform,box-shadow,border-color,background-color] duration-150',
                            'hover:-translate-y-px hover:border-[var(--accent-edge)] hover:bg-[var(--accent-tint)] hover:shadow-[0_2px_0_rgba(26,26,31,0.03),0_4px_10px_-2px_rgba(26,26,31,0.12)]',
                            'active:translate-y-px active:scale-[0.98] active:bg-[var(--accent-tint-strong)] active:shadow-none',
                            'motion-reduce:transition-none motion-reduce:hover:translate-y-0',
                        )}
                        data-testid="start-example"
                    >
                        <example.icon size={14} className="shrink-0 text-accent-text" aria-hidden="true" />
                        {example.text}
                    </button>
                ))}
            </div>
        </div>
    );
}
