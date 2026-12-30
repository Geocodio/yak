import { Search, SquarePlus, Wrench, type LucideIcon } from 'lucide-react';
import { useLayoutEffect, useMemo, useRef, useState, type ComponentProps } from 'react';
import { YakMark } from '@/components/brand/YakMark';
import { RepositoryAccessCard } from '@/components/repositoryAccess/RepositoryAccessCard';
import { NO_REPOSITORY } from '@/components/threads/start/RepositoryPicker';
import { StartThreadPanel } from '@/components/threads/start/StartThreadPanel';
import { useRepositoryAccess } from '@/repositoryAccess/useRepositoryAccess';
import type { Fetched } from '@/types/async';
import type { OpenPullRequest, PickedWork } from '@/types/existing-work';
import type { LinearTicket, LinearTicketsData } from '@/types/linear';
import { ContourField } from './ContourField';
import { LinearTicketsPanel } from './linear/LinearTicketsPanel';
import { MyPullRequests } from './MyPullRequests';
import { PromptExamples } from './PromptParts';
import { StartFieldContext, type StartExample, type StartFieldHandle, type StartWork } from './StartFieldContext';

const EXAMPLES: { icon: LucideIcon; text: string; mode: StartExample['mode'] }[] = [
    { icon: Wrench, text: 'Fix the footer links on mobile', mode: 'fix' },
    { icon: SquarePlus, text: 'Add an FAQ section to the pricing page', mode: 'fix' },
    { icon: Search, text: 'Find out why docs search feels slow', mode: 'research' },
];

/** The composer keeps 550 pixels beside the narrowest panel of tickets, so a laptop has room for both. */
const ROOM_FOR_TICKETS_PX = 900;

/** An open ticket is at least 560 pixels wide. Below this width it leaves too little of the composer, so it covers it. */
const ROOM_FOR_OPEN_TICKET_PX = 980;

type Props = Omit<ComponentProps<typeof StartThreadPanel>, 'example' | 'startWork' | 'pickedTicket' | 'onTicketDrop'> & { testId: string; /** Greets somebody who is new here by name, in place of the usual headline. */ welcomeName?: string; myPullRequests: Fetched<OpenPullRequest[]>; linearTickets: LinearTicketsData | null; /** A pull request to take over with its request filled in, as from a review page. */ addressStart?: { work: PickedWork; text: string } };

/**
 * The start screen: contour terrain behind a centred column with the mark, the
 * headline, the composer, a few example requests and the viewer's open pull requests. The terrain reacts to the
 * composer through `StartFieldContext`.
 *
 * Until the person has a repository to work in, a card in the composer's place says what to do about it.
 *
 * The viewer's Linear tickets stand beside the column, or in it under the composer where there is no room.
 *
 * The column starts at a fixed height and the pull requests come last, so nothing moves when GitHub answers.
 */
export function StartScreen({ testId, myPullRequests, linearTickets, addressStart, welcomeName, ...panelProps }: Props) {
    const { view } = useRepositoryAccess(panelProps.repos.length > 0, panelProps.reloadOnly);
    const [isWithoutRepository, setIsWithoutRepository] = useState(false);
    const isBlocked = view !== null && !isWithoutRepository;
    const composerRef = useRef<HTMLDivElement>(null);
    const handleRef = useRef<StartFieldHandle | null>(null);
    const [example, setExample] = useState<StartExample | undefined>(addressStart === undefined ? undefined : { id: 1, text: addressStart.text, mode: 'fix' });
    const [startWork, setStartWork] = useState<StartWork | undefined>(addressStart === undefined ? undefined : { id: 2, work: addressStart.work });
    const pickCount = useRef(2);
    const [ticket, setTicket] = useState<LinearTicket | null>(null);
    const pickedTicket = ticket === null || linearTickets === null ? null : { ticket, repository: linearTickets.fetched.data?.repositoryByTeam[ticket.teamKey] ?? null, movesTickets: linearTickets.movesTickets };
    const screenRef = useRef<HTMLDivElement>(null);
    const [room, setRoom] = useState<'none' | 'list' | 'ticket'>('none');
    const hasRoomBeside = room !== 'none';

    // The width of the screen itself counts: the sidebar beside it opens, closes and resizes.
    useLayoutEffect(() => {
        const screen = screenRef.current;

        if (screen === null) {
            return undefined;
        }
        const measure = () => setRoom(screen.clientWidth >= ROOM_FOR_OPEN_TICKET_PX ? 'ticket' : screen.clientWidth >= ROOM_FOR_TICKETS_PX ? 'list' : 'none');
        measure();
        const observer = new ResizeObserver(measure);
        observer.observe(screen);

        return () => observer.disconnect();
    }, []);

    // A stable proxy, so the composer never re-renders when the field mounts.
    const field = useMemo<StartFieldHandle>(
        () => ({
            wave: () => handleRef.current?.wave(),
        }),
        [],
    );

    const tickets = view === null && linearTickets !== null && (
        <LinearTicketsPanel data={linearTickets} isDocked={hasRoomBeside} isCovering={room === 'list'} pickedIdentifier={ticket?.identifier ?? null} onPick={setTicket} />
    );

    return (
        <div ref={screenRef} className="relative flex min-h-0 flex-1">
            <div className="relative min-h-0 min-w-0 flex-1 overflow-y-auto" data-testid={testId}>
                <div className="relative flex min-h-full items-start justify-center overflow-hidden pb-8 pl-[max(16px,env(safe-area-inset-left))] pr-[max(16px,env(safe-area-inset-right))] lg:px-4 pt-[max(60px,calc(50svh-350px))]">
                    <ContourField anchorRef={composerRef} handleRef={handleRef} />
                    <div className="relative z-[2] flex w-full min-w-0 max-w-[700px] flex-col items-center" data-testid="start-screen">
                        <YakMark className="mb-2.5 size-[52px] drop-shadow-[0_6px_10px_rgba(26,26,31,0.14)] sm:size-[60px]" title="Yak" />
                        <h1 className="start-glow text-center text-[clamp(28px,5.4vw,40px)] font-semibold leading-[1.1] tracking-[-0.028em] text-balance text-body">{welcomeName === undefined ? 'Where to next?' : isBlocked ? `Welcome to Yak, ${welcomeName}` : 'What should Yak do first?'}</h1>
                        <p className="start-glow mb-[26px] mt-3 max-w-[44ch] text-center text-[15px] leading-normal text-balance text-muted">
                            {welcomeName !== undefined && !isBlocked ? 'Start with one thread. When the work grows, you can make it a project.' : 'Point Yak at a problem. You get a preview to click through and a pull request to review.'}
                        </p>

                        <div ref={composerRef} className="w-full">
                            {isBlocked ? (
                                <RepositoryAccessCard view={view} onStartWithoutRepository={() => setIsWithoutRepository(true)} />
                            ) : (
                                <StartFieldContext value={field}>
                                    <StartThreadPanel {...panelProps} initialRepository={view === null ? panelProps.initialRepository : NO_REPOSITORY} example={example} startWork={startWork} pickedTicket={pickedTicket} onTicketDrop={() => setTicket(null)} />
                                </StartFieldContext>
                            )}
                        </div>

                        {view === null && (
                            <>
                                {!hasRoomBeside && tickets}
                                {linearTickets?.fetched.data == null && <PromptExamples examples={EXAMPLES} onPick={({ text, mode }) => setExample({ id: ++pickCount.current, text, mode })} testId="start-examples" />}
                                <MyPullRequests fetched={myPullRequests} onContinue={(work) => setStartWork({ id: ++pickCount.current, work })} />
                            </>
                        )}
                    </div>
                </div>
            </div>
            {hasRoomBeside && tickets}
        </div>
    );
}
