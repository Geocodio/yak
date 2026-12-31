import { Link, router } from '@inertiajs/react';
import { Button, ConfirmDialog, cn } from '@geocodio/console-ui';
import { ChevronRight } from 'lucide-react';
import { useState } from 'react';
import { formatDay } from '@/lib/format';
import { close } from '@/routes/observations';
import { show } from '@/routes/threads';
import { refreshThreadList } from '@/lib/threadStar';
import type { ErrorKind, QuietError } from '@/types/errorFixes';
import { KIND_TITLES, closable, ownerWords, quietKinds } from './errorFixes';
import { Fold } from '@/components/Fold';

/** The first and the last day of the threads, as one or two dates. */
function days(errors: QuietError[]): string {
    const dates = errors.flatMap(({ at }) => (at === null ? [] : [at])).sort();
    const [first, last] = [dates[0], dates.at(-1)].map((date) => (date === undefined ? '' : formatDay(date)));

    return first === last ? first : `${first} to ${last}`;
}

/** The errors without a pull request or a question, folded by what started them, and one button that closes them all. */
export function QuietErrors({ quiet, count }: { quiet: QuietError[]; count: number }) {
    const [open, setOpen] = useState<ErrorKind[]>([]);
    /** The threads the person saw when they pressed the button; a thread that arrives later is not one of them. */
    const [asked, setAsked] = useState<string[]>([]);
    const [isAsking, setIsAsking] = useState(false);
    const [isClosing, setIsClosing] = useState(false);
    const [hasFailed, setHasFailed] = useState(false);
    const mayClose = closable(quiet);
    const threads = (number: number) => `${number} ${number === 1 ? 'thread' : 'threads'}`;

    const closeThem = () => {
        const fail = () => {
            setHasFailed(true);

            return false;
        };
        setIsAsking(false);
        setHasFailed(false);
        setIsClosing(true);
        router.post(close.url(), { threads: asked }, {
            preserveScroll: true,
            preserveState: true,
            onSuccess: refreshThreadList,
            onHttpException: fail,
            onNetworkError: fail,
            onFinish: () => setIsClosing(false),
        });
    };

    return (
        <section id="nothing-to-merge" className="mt-8 scroll-mt-4" aria-labelledby="nothing-to-merge-title" data-testid="errors-quiet">
            <div className="flex items-center gap-3">
                <h2 id="nothing-to-merge-title" className="min-w-0 flex-1 text-[15px] font-semibold tracking-tight text-body">
                    Nothing to merge <span className="tnum ml-1 font-normal text-muted">{count}</span>
                </h2>
                {mayClose.length > 0 ? (
                    <Button variant="secondary" pending={isClosing} onClick={() => { setAsked(mayClose.map(({ id }) => id)); setIsAsking(true); }} data-testid="errors-close-all">
                        {mayClose.length === count ? `Close all ${count}` : `Close ${mayClose.length}`}
                    </Button>
                ) : null}
            </div>
            <p className="mt-1 text-[13px] text-muted">Yak looked at these. None has an open pull request or a question.</p>
            {hasFailed ? <p role="alert" className="mt-2 text-[13px] text-fail" data-testid="errors-close-failed">Yak could not close them. Nothing changed. Try again.</p> : null}
            <div className="mt-3 divide-y divide-hair border-y border-hair">
                {quietKinds(quiet).map(({ kind, errors }) => {
                    const isOpen = open.includes(kind);

                    return (
                        <div key={kind}>
                            <button
                                type="button"
                                aria-expanded={isOpen}
                                onClick={() => setOpen(isOpen ? open.filter((other) => other !== kind) : [...open, kind])}
                                className="flex min-h-11 w-full cursor-pointer items-center gap-2 px-1 text-left text-[13px] text-body hover:bg-panel-2 sm:px-3"
                                data-testid={`errors-quiet-${kind}`}
                            >
                                <ChevronRight size={14} aria-hidden className={cn('shrink-0 text-muted transition-[rotate] duration-150 motion-reduce:transition-none', isOpen && 'rotate-90')} />
                                <span className="font-medium">{KIND_TITLES[kind]}</span>
                                <span className="tnum text-muted">{errors.length}</span>
                                <span className="ml-auto shrink-0 text-[12px] text-muted">{days(errors)}</span>
                            </button>
                            <Fold isOpen={isOpen}>
                                <ul className="pb-2 pl-7 sm:pl-9">
                                    {errors.map((error) => (
                                        <li key={error.id} className="flex min-w-0 items-baseline gap-2 text-[13px]">
                                            <Link href={show.url(error.id)} className="min-w-0 truncate py-1.5 text-body hover:underline max-sm:py-2.5">{error.title}</Link>
                                            <span className="ml-auto shrink-0 pr-1 text-[12px] text-muted sm:pr-3">{ownerWords(error.owner) ?? (error.at === null ? '' : formatDay(error.at))}</span>
                                        </li>
                                    ))}
                                </ul>
                            </Fold>
                        </div>
                    );
                })}
            </div>
            {count > quiet.length ? <p className="mt-2 text-[12px] text-muted">These are the {quiet.length} newest. The older ones show once these are closed.</p> : null}
            <ConfirmDialog
                open={isAsking}
                onOpenChange={setIsAsking}
                title={`Close ${threads(asked.length)}?`}
                body="Yak stops their sandboxes. You can open a closed thread again. A thread that has work again by now stays open."
                confirmLabel={`Close ${threads(asked.length)}`}
                confirmTestId="errors-close-confirm"
                onConfirm={closeThem}
            />
        </section>
    );
}
