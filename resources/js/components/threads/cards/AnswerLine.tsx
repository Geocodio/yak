import { Button, cn } from '@geocodio/console-ui';
import { useEffect, useRef, useState } from 'react';
import type { AnswerLineWords } from './answerLine';
import { QUESTIONS_ID } from './questionPin';

/** How much of the cards must show before the line makes room for them: about its own height. */
const PEEK_PIXELS = 64;

/**
 * One line above the composer while the reader has scrolled away from the questions, with the way back. It lies over the
 * end of the view and takes no height, so nothing in the thread moves when it comes or goes.
 */
export function AnswerLine({ words }: { words: AnswerLineWords }) {
    const line = useRef<HTMLDivElement>(null);
    const [isAway, setIsAway] = useState(false);

    useEffect(() => {
        const cards = document.getElementById(QUESTIONS_ID);

        if (cards === null || line.current === null) {
            return;
        }

        const observer = new IntersectionObserver((entries) => setIsAway(entries.at(-1)?.isIntersecting === false), { root: line.current.parentElement, rootMargin: `0px 0px -${PEEK_PIXELS}px 0px` });
        observer.observe(cards);

        return () => observer.disconnect();
    }, []);

    const goToQuestions = () => {
        const cards = document.getElementById(QUESTIONS_ID);
        cards?.scrollIntoView({ block: 'start', behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth' });
        (cards?.querySelector<HTMLElement>('[tabindex="-1"]') ?? cards)?.focus({ preventScroll: true });
    };

    return (
        <div ref={line} className="peer sticky -bottom-5 z-[2] h-0" data-shown={isAway}>
            {/* The text of the thread fades out behind the line. */}
            <div aria-hidden className={cn('pointer-events-none absolute -inset-x-4 bottom-0 h-20 bg-linear-to-t from-app from-40% to-transparent transition-opacity duration-200 motion-reduce:transition-none sm:-inset-x-8', !isAway && 'opacity-0')} />
            <div
                inert={!isAway}
                className={cn('absolute inset-x-0 bottom-2 mx-auto flex max-w-[820px] items-center gap-2.5 rounded-card border border-hair-strong bg-panel py-1.5 pr-1.5 pl-3.5 text-[13px] shadow-overlay transition-[opacity,translate] duration-200 ease-(--ease-out-quart) motion-reduce:transition-none', !isAway && 'pointer-events-none translate-y-3 opacity-0')}
                data-testid="answer-line"
            >
                <span aria-hidden className={cn('size-2 flex-none rounded-full', words.hasFailed ? 'bg-fail' : 'bg-warn')} />
                <p className="min-w-0 flex-1 truncate">
                    <span className="font-semibold">{words.title}</span>
                    <span className="text-muted"> · {words.detail}</span>
                </p>
                <Button variant="primary" onClick={goToQuestions} className="max-lg:min-h-11" data-testid="answer-line-go">
                    {words.action}
                </Button>
            </div>
        </div>
    );
}
