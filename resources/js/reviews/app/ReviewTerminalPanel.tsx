import { Button, cn } from '@geocodio/console-ui';
import { Moon, Trash2 } from 'lucide-react';
import { useMemo, useState } from 'react';
import { Segmented } from '@/components/connections/Segmented';
import { store } from '@/routes/reviews/app/terminal-sessions';
import { PreviewCard } from '@/threads/panels/preview/PreviewStateCard';
import { Shells } from '@/threads/panels/terminal/Shells';
import type { ShellPlace } from '@/threads/panels/terminal/terminalProtocol';
import { canHaveShell } from './appRules';
import { AppNotOpen, CopyState, Line, NewCommits, OfflineLine } from './CopyState';
import type { ReviewCopy, Side } from './types';
import type { ReviewApp } from './useReviewApp';

type Props = {
    app: ReviewApp;
    userId: number;
    /** Puts the focus on something outside of the terminal, for a person who uses only the keyboard. */
    onLeave: () => void;
};

/** The "Terminal" place of a review: shells in the person's own running copy. */
export function ReviewTerminalPanel({ app, userId, onLeave }: Props) {
    const [side, setSide] = useState<Side>('head');
    const [isBaseOpened, setIsBaseOpened] = useState(false);
    const { state } = app;

    if (app.load === 'failed' || state === null || !state.canRun) {
        return <AppNotOpen app={app} />;
    }

    const choose = (next: Side): void => {
        setSide(next);
        setIsBaseOpened((was) => was || next === 'base');
    };

    return (
        <div className="flex min-h-0 min-w-0 flex-1 flex-col" data-testid="review-terminal">
            {!app.isOnline && <OfflineLine>You are offline. The terminal connects again when you are back.</OfflineLine>}
            {app.error !== null && <Line>{app.error}</Line>}
            <NewCommits app={app} />
            <div className="flex shrink-0 flex-wrap items-center gap-x-3 gap-y-2 border-b border-hair bg-panel px-3 py-2 text-[12.5px]">
                <p className="m-0 font-medium text-body" data-testid="review-terminal-side">{side === 'base' ? 'Your copy before this change' : 'Your copy with this change'}</p>
                {(state.copies.base !== null || side === 'base') && <Segmented label="The copy that the terminal opens in" value={side} options={[{ value: 'base', label: 'Before' }, { value: 'head', label: 'After' }]} onChange={choose} />}
                <span className="ml-auto text-muted max-sm:hidden">Press Esc, then Tab to leave the terminal</span>
            </div>
            {/* The shells of the copy that is not shown keep running. */}
            <SideShells app={app} copy={state.copies.head} side="head" isShown={side === 'head'} userId={userId} onLeave={onLeave} />
            {isBaseOpened && <SideShells app={app} copy={state.copies.base} side="base" isShown={side === 'base'} userId={userId} onLeave={onLeave} />}
        </div>
    );
}

function SideShells({ app, copy, side, isShown, userId, onLeave }: { app: ReviewApp; copy: ReviewCopy | null; side: Side; isShown: boolean; userId: number; onLeave: () => void }) {
    const { repoSlug, number, setOpenShells } = app;
    const place = useMemo<ShellPlace>(() => ({ kind: 'copy', url: store.url({ repoSlug, number }), headers: { 'X-Ask-Person': String(userId) }, body: { side } }), [repoSlug, number, userId, side]);
    const countShells = useMemo(() => (count: number) => setOpenShells(side, count), [setOpenShells, side]);

    return (
        <div className={cn('min-h-0 flex-1 flex-col', isShown ? 'flex' : 'hidden')} data-keeps-keys={copy !== null && canHaveShell(copy) ? '' : undefined}>
            {copy !== null && canHaveShell(copy)
                ? <><AppNews copy={copy} /><Shells place={place} isOnline={app.isOnline} onLeave={onLeave} onOpenCount={countShells} /></>
                : side === 'base' && (copy === null || copy.state === 'asleep')
                  ? <BaseIsAway app={app} isRemoved={copy === null} />
                  : <CopyState app={app} copy={copy} isBase={side === 'base'} subtitle={copy?.hadShell === true ? 'The shells you had open ended. A new one opens by itself.' : 'The shell opens after the checkout and the install, before the app is ready.'} />}
        </div>
    );
}

/** The shell is there before the app, and also without it. */
function AppNews({ copy }: { copy: ReviewCopy }) {
    if (copy.state === 'running') {
        return null;
    }

    return (
        <p className="m-0 flex shrink-0 items-center gap-2 border-b border-hair bg-panel px-3 py-2 text-[12.5px] text-body" role="status">
            <span className={cn('size-2 shrink-0 rounded-pill', copy.state === 'failed' ? 'bg-fail' : 'bg-warn')} aria-hidden />
            {copy.state === 'failed' ? 'The app in this copy did not start. The reason is under App, and you can look for the cause here.' : 'The app in this copy still starts.'}
        </p>
    );
}

/** The page wakes the copy with the change by itself. The other one waits for the person. */
function BaseIsAway({ app, isRemoved }: { app: ReviewApp; isRemoved: boolean }) {
    return (
        <PreviewCard
            testId="review-terminal-base-away"
            icon={isRemoved ? <Trash2 size={16} /> : <Moon size={16} />}
            title={isRemoved ? 'The copy before this change was removed' : 'The copy before this change is asleep'}
            subtitle={isRemoved ? 'Open "Before" under App to start it again.' : 'The shells in it ended. What you changed in it is still there.'}
        >
            {!isRemoved && <div><Button variant="primary" pending={app.pending === 'open'} disabled={!app.isOnline} onClick={() => app.openCopy('base')}>Wake it up</Button></div>}
        </PreviewCard>
    );
}
