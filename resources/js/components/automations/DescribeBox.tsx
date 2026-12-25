import { router } from '@inertiajs/react';
import { cn } from '@geocodio/console-ui';
import { TriangleAlert } from 'lucide-react';
import { useRef, useState, type KeyboardEvent } from 'react';
import { PROMPT_CARD, PromptButton, PromptKeys } from '@/components/start/PromptParts';
import { store } from '@/routes/automations/setup';
import { DrawingBoard } from './DrawingBoard';
import { firstError } from './automationActions';
import { homeZone } from './schedule';
import { canDraw, charactersLeft, DESCRIBE_PLACEHOLDER, MAX_LENGTH } from './templateList';

type Props = {
    text: string;
    onTextChange: (text: string) => void;
    /** The heading is bigger while the page has no automation of its own yet. */
    isHero: boolean;
    isAvailable: boolean;
    textareaRef: React.RefObject<HTMLTextAreaElement | null>;
};

/**
 * "What do you want to keep an eye on?" One sentence starts a setup run; Yak reads the repositories and draws the automation
 * for a person to check. While the request is out the board draws itself, and an error stays next to the sentence.
 */
export function DescribeBox({ text, onTextChange, isHero, isAvailable, textareaRef }: Props) {
    const [isDrawing, setIsDrawing] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const submitRef = useRef<() => void>(() => undefined);
    const left = charactersLeft(text);

    const submit = () => {
        if (!canDraw(text, isDrawing) || !isAvailable) {
            return;
        }
        setError(null);
        router.post(store.url(), { text: text.trim(), timezone: homeZone() }, {
            preserveScroll: true,
            onStart: () => setIsDrawing(true),
            onError: (errors) => setError(firstError(errors)),
            onFinish: () => setIsDrawing(false),
        });
    };
    submitRef.current = submit;

    const onKeyDown = (event: KeyboardEvent<HTMLTextAreaElement>) => {
        if ((event.metaKey || event.ctrlKey) && event.key === 'Enter') {
            event.preventDefault();
            submitRef.current();
        }
    };

    return (
        <section aria-labelledby="describe-heading" data-testid="automation-describe">
            <h2 id="describe-heading" className={cn('font-semibold tracking-[-0.01em] text-body', isHero ? 'text-center text-[22px] max-sm:text-[19px]' : 'px-1 text-[14px]')}>What do you want to keep an eye on?</h2>
            {!isHero && <p className="mt-0.5 px-1 text-[12.5px] text-muted">Yak reads your repositories and draws it for you to check.</p>}
            {isHero && <p className="mx-auto mt-1.5 max-w-[470px] text-center text-[13.5px] leading-relaxed text-muted">Describe it in a sentence. Yak looks at your repositories and draws the automation for you to check.</p>}
            <div className={cn('overflow-hidden bg-panel transition-shadow duration-200 motion-reduce:transition-none', PROMPT_CARD, isHero ? 'mt-4' : 'mt-2', isDrawing && 'opacity-95')}>
                <div className="px-4 pb-1 pt-3.5">
                    <textarea
                        ref={textareaRef}
                        rows={isHero ? 3 : 2}
                        value={text}
                        maxLength={MAX_LENGTH}
                        readOnly={isDrawing}
                        onChange={(event) => onTextChange(event.target.value)}
                        onKeyDown={onKeyDown}
                        aria-label="Describe what to keep an eye on"
                        aria-invalid={error !== null ? true : undefined}
                        aria-describedby={error !== null ? 'describe-error' : undefined}
                        placeholder={DESCRIBE_PLACEHOLDER}
                        className="w-full min-w-0 resize-none border-0 bg-transparent px-0 py-[3px] text-[16px] leading-[1.5] tracking-[-0.006em] text-body caret-accent-text outline-none placeholder:text-faint read-only:opacity-70 focus:ring-0"
                        data-testid="automation-text"
                    />
                </div>
                <div className="flex items-center gap-2 px-3 pb-3 pt-1.5">
                    {left !== null && <span className="text-[12px] text-muted">{left} left</span>}
                    <span className="ml-auto flex items-center gap-2">
                        <PromptKeys />
                        <PromptButton onClick={submit} isBusy={isDrawing} disabled={!canDraw(text, isDrawing) || !isAvailable} data-testid="automation-set-up">
                            {isDrawing ? 'Drawing it' : 'Draw it'}
                        </PromptButton>
                    </span>
                </div>
                {isDrawing && (
                    <div className="border-t border-hair bg-panel-2/40 px-4 py-4" role="status" data-testid="automation-drawing">
                        <DrawingBoard isDrawing />
                        <p className="mt-3 text-center text-[12.5px] text-muted">Starting a run that reads your repositories. It opens in a thread.</p>
                    </div>
                )}
            </div>
            {error !== null && (
                <p id="describe-error" role="alert" className="row-enter mt-2.5 flex items-start gap-2 rounded-control bg-fail-soft px-3 py-2 text-[13px] text-body" data-testid="automation-describe-error">
                    <TriangleAlert size={15} className="mt-0.5 shrink-0 text-fail" aria-hidden="true" />
                    <span className="min-w-0 wrap-anywhere">{error} Your sentence is still here, so you can try again.</span>
                </p>
            )}
        </section>
    );
}
