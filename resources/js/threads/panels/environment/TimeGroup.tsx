import { Button } from '@geocodio/console-ui';
import { ChartGantt } from 'lucide-react';
import { sendBoardCommand } from '@/commandPalette/threadDataActions';
import { roughDuration, SPAN_WORDS, wallClockOf } from '@/components/threads/board/boardTime';
import { isLive } from '@/components/threads/board/boardWords';
import { useNow } from '@/components/threads/board/useNow';
import type { PanelProps } from '@/threads/panels';
import { OverviewGroup } from './OverviewRow';

const KINDS = ['waiting', 'working', 'checks'] as const;

/** Where the time of the whole job went, as one bar and its parts in words. The timeline on the board has the details. */
export function TimeGroup({ board = null, onShowConversation }: PanelProps) {
    const isRunning = board?.rows.some(isLive) ?? false;
    const now = useNow(isRunning);
    const clock = board === null ? null : wallClockOf(board.rows, now);

    if (clock === null || clock.total === 0) {
        return null;
    }

    const parts = KINDS.filter((kind) => clock[kind] > 0);

    return (
        <OverviewGroup title="Time" aside={<span className="ml-auto text-[12px] font-normal text-muted tabular-nums">{roughDuration(clock.total)}{isRunning ? ' so far' : ''}</span>} testId="overview-time">
            <div className="flex h-2 gap-0.5" aria-hidden>
                {parts.map((kind) => (
                    <i key={kind} className="board-bar min-w-1 rounded-[3px]" data-kind={kind} style={{ flexGrow: clock[kind], flexBasis: 0 }} />
                ))}
            </div>
            <dl className="mt-2 mb-0 grid grid-cols-[minmax(0,1fr)_auto] gap-y-1 text-[13px]">
                {parts.map((kind) => (
                    <div key={kind} className="contents">
                        <dt className="flex items-center gap-2 text-muted">
                            <i className="board-bar size-2.5 rounded-[3px]" data-kind={kind} aria-hidden />
                            {SPAN_WORDS[kind]}
                        </dt>
                        <dd className="m-0 text-right font-medium text-body tabular-nums">{roughDuration(clock[kind])}</dd>
                    </div>
                ))}
            </dl>
            <Button
                variant="secondary"
                className="mt-2.5 w-full justify-center"
                icon={<ChartGantt aria-hidden />}
                onClick={() => {
                    onShowConversation?.();
                    // On a phone the conversation shows up only after its tab is picked.
                    requestAnimationFrame(() => sendBoardCommand('timeline'));
                }}
                data-testid="overview-show-timeline"
            >
                Show the timeline
            </Button>
        </OverviewGroup>
    );
}
