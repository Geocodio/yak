import { Popover } from '@base-ui/react/popover';
import { cn } from '@geocodio/console-ui';
import { Link, router } from '@inertiajs/react';
import { ChevronDown, ChevronRight, RotateCcw } from 'lucide-react';
import { useState } from 'react';
import { show } from '@/routes/threads';
import type { IdeaBuild } from '@/types/threads';

const DOTS: Record<string, string> = { info: 'bg-info', ok: 'bg-ok', warn: 'bg-warn', bad: 'bg-fail' };
/** The name of a build in a repository that the viewer cannot open. */
export const UNSEEN_BUILD = 'A build of this idea';

export function BuildDot({ tone }: { tone: string }) {
    return <span aria-hidden className={cn('inline-block size-2 shrink-0 rounded-pill', DOTS[tone] ?? 'bg-faint')} />;
}

/** The builds of an idea, each a link to its thread when the viewer can open it. */
export function IdeaBuildList({ builds, onOpen }: { builds: IdeaBuild[]; onOpen: () => void }) {
    const line = 'flex min-h-11 items-center gap-2.5 rounded-control px-2.5 py-1.5 text-[13px] text-body no-underline';

    return (
        <ul className="m-0 flex list-none flex-col p-0" aria-label="Builds of this idea" data-testid="idea-builds">
            {builds.map(({ key, id, title, text, tone }) => {
                const words = (
                    <>
                        <BuildDot tone={tone} />
                        <span className="min-w-0 flex-1">
                            <span className="block truncate font-medium" title={title ?? undefined}>{title ?? UNSEEN_BUILD}</span>
                            <span className="block truncate text-[12px] text-muted">{text}{id === null && '. You cannot open it.'}</span>
                        </span>
                    </>
                );

                return (
                    <li key={key} data-testid={`idea-build-${key}`}>
                        {id === null ? <span className={line}>{words}</span> : (
                            <Link href={show.url(id)} onClick={onOpen} className={cn(line, 'hover:bg-panel-2')}>{words}<ChevronRight size={13} aria-hidden className="shrink-0 text-faint" /></Link>
                        )}
                    </li>
                );
            })}
        </ul>
    );
}

/** How many builds an idea has, with the list. `onBuildAgain` is there once every text of the idea has a build. */
export function IdeaBuildsButton({ builds, onBuildAgain, className }: { builds: IdeaBuild[]; onBuildAgain?: () => void; className?: string }) {
    const [isOpen, setIsOpen] = useState(false);
    const change = (open: boolean): void => {
        setIsOpen(open);

        // A build goes on in its own thread, which this page does not listen to.
        if (open) {
            router.reload({ only: ['idea'], showProgress: false, onHttpException: () => false, onNetworkError: () => false });
        }
    };

    return (
        <Popover.Root open={isOpen} onOpenChange={change}>
            <Popover.Trigger className={className} data-testid="idea-builds-button">
                {builds.length} {builds.length === 1 ? 'build' : 'builds'}
                <ChevronDown size={13} className="text-muted" aria-hidden />
            </Popover.Trigger>
            <Popover.Portal>
                <Popover.Positioner side="bottom" align="end" sideOffset={6} className="z-50 outline-none">
                    <Popover.Popup aria-label="Builds of this idea" className="ui-floating max-h-[min(60vh,28rem)] w-[23rem] max-w-[calc(100vw-24px)] overflow-y-auto rounded-[10px] border border-hair-strong bg-panel p-1.5 text-body shadow-overlay outline-none" data-testid="idea-builds-popup">
                        <IdeaBuildList builds={builds} onOpen={() => setIsOpen(false)} />
                        {onBuildAgain !== undefined && (
                            <div className="mt-1 border-t border-hair pt-1">
                                <button type="button" onClick={() => { setIsOpen(false); onBuildAgain(); }} className="flex min-h-9 w-full cursor-pointer items-center gap-2 rounded-control px-2.5 text-left text-[13px] text-muted hover:bg-panel-2 hover:text-body" data-testid="idea-build-again"><RotateCcw size={13} aria-hidden />Build again</button>
                            </div>
                        )}
                    </Popover.Popup>
                </Popover.Positioner>
            </Popover.Portal>
        </Popover.Root>
    );
}
