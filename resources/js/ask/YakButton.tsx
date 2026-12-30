import { cn } from '@geocodio/console-ui';
import { ShortcutTip } from '@/components/ShortcutTip';
import { playYak, toggleConversation, useAsk } from './askStore';
import { moodOf, yakLabel } from './progress';
import { YakHead } from './YakHead';

/** Where the yak lives: at the top of the rail, in the middle of the phone's bar, or at the top right of a thread on a phone. */
type Place = 'rail' | 'bar' | 'thread';

const BUTTON: Record<Place, string> = {
    rail: 'mb-1 h-11 w-10',
    bar: 'h-[52px] w-full',
    thread: 'size-10',
};
const HEAD: Record<Place, string> = {
    rail: 'h-[42px] w-8',
    bar: 'h-10 w-[30px]',
    thread: 'h-8 w-6',
};
/** The words come out on the side where the page has room. */
const PEEK: Record<Place, string> = {
    rail: 'left-[calc(100%+6px)] top-1/2 -translate-y-1/2',
    bar: 'bottom-[calc(100%+8px)] left-1/2 -translate-x-1/2',
    thread: 'top-[calc(100%+4px)] right-0',
};

/** The yak that keeps the conversation. It shows that Yak works, has an answer or needs a look, and opens the conversation. */
export function YakButton({ place }: { place: Place }) {
    const { messages, unsent, isOnline, isOpen, peek, move } = useAsk();
    const mood = moodOf(messages, unsent);

    const button = (
        <button
            type="button"
            aria-label={yakLabel(mood, isOnline)}
            aria-expanded={isOpen}
            title={place === 'rail' ? undefined : 'Your conversation with Yak'}
            onClick={() => {
                playYak('tap');
                toggleConversation();
            }}
            data-testid="ask-yak"
            data-mood={[mood.working && 'working', mood.news > 0 && 'news', mood.bad && 'bad', !isOnline && 'offline'].filter(Boolean).join(' ')}
            className={cn('relative flex cursor-pointer items-center justify-center rounded-control outline-offset-[-2px] select-none [-webkit-tap-highlight-color:transparent]', BUTTON[place])}
        >
            <span className="relative">
                <YakHead mood={{ working: mood.working && isOnline, fresh: mood.news > 0, bad: mood.bad }} move={move} className={cn('ask-yak', HEAD[place], !isOnline && 'is-offline')} />
                {(mood.news > 0 || mood.bad) && (
                    <span key={`${mood.bad}${mood.news}`} className={cn('ask-sign tnum absolute -top-1 -right-2 flex h-[17px] min-w-[17px] items-center justify-center rounded-pill px-1 text-[10.5px] leading-none font-semibold ring-2 ring-sidebar', mood.bad ? 'bg-fail text-panel' : 'bg-accent text-accent-ink')} data-testid="ask-sign" aria-hidden="true">
                        {mood.bad ? '!' : mood.news > 9 ? '9+' : mood.news}
                    </span>
                )}
            </span>
        </button>
    );

    return (
        <div className={cn('relative flex shrink-0 justify-center', place === 'bar' && 'w-full')}>
            {place === 'rail' ? <ShortcutTip label={isOpen ? 'Close the conversation' : 'Talk to Yak'} shortcut="askYak">{button}</ShortcutTip> : button}
            <span role="status" className={cn('pointer-events-none absolute z-30', PEEK[place])}>
                {peek !== null && !isOpen && <span key={peek.turn} className="ask-peek block max-w-[min(280px,70vw)] truncate rounded-control border border-hair bg-panel px-2.5 py-1.5 text-[12.5px] font-medium text-body shadow-card" data-testid="ask-peek">{peek.text}</span>}
            </span>
        </div>
    );
}
