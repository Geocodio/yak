import { Button, Textarea, cn } from '@geocodio/console-ui';
import { Database, Loader2, Plus, X } from 'lucide-react';
import { useState } from 'react';
import { commandsOf, sourceLabel } from './appRules';
import { WhatYakRan } from './CaseOutput';
import { CopyOutput } from './CopyOutput';
import type { ReviewCase, Side } from './types';
import type { ReviewApp } from './useReviewApp';

type Props = {
    app: ReviewApp;
    selected: ReviewCase | null;
    side: Side;
    /** The case that is open did not work out, so its chip has a dot. */
    hasTrouble: boolean;
    onChoose: (row: ReviewCase) => void;
    onOpenPlace: (place: string) => void;
    /** Goes to the video of this pull request. Leave it out when there is none. */
    onWatchVideo?: () => void;
};

const LINK = 'shrink-0 cursor-pointer whitespace-nowrap text-[12.5px] font-medium text-accent-text hover:underline max-sm:min-h-8';

/** The cases of a pull request, why they were picked, and what Yak ran for the open one. */
export function CaseBar({ app, selected, side, hasTrouble, onChoose, onOpenPlace, onWatchVideo }: Props) {
    const [showsWhy, setShowsWhy] = useState(false);
    const [showsRan, setShowsRan] = useState(false);
    const [isWriting, setIsWriting] = useState(false);
    const state = app.state!;
    const copy = state.copies[side];
    const isPicking = state.picking.state === 'picking' || state.picking.state === 'none';

    return (
        <div className="flex shrink-0 flex-col gap-2 border-b border-hair bg-panel-2/50 px-3 py-2.5" data-testid="review-cases">
            <div className="flex items-center gap-1.5 max-sm:-mx-3 max-sm:overflow-x-auto max-sm:px-3 sm:flex-wrap" role="group" aria-label="Cases">
                {state.cases.map((row) => {
                    const isSelected = selected === row;

                    return (
                        <button
                            key={`${row.setId}:${row.key}`}
                            type="button"
                            aria-pressed={isSelected}
                            title={isSelected ? 'Set this case up again' : row.reason}
                            disabled={app.pending === 'choose'}
                            onClick={() => onChoose(row)}
                            className={cn(
                                'inline-flex h-7 shrink-0 cursor-pointer items-center gap-1.5 rounded-control border px-2.5 text-[12.5px] font-medium whitespace-nowrap transition-colors duration-150 disabled:cursor-default motion-reduce:transition-none max-sm:h-9 max-sm:rounded-pill max-sm:px-3.5',
                                isSelected ? 'border-[var(--text)] bg-[var(--text)] text-[var(--panel)]' : 'border-hair bg-panel text-body hover:bg-panel-2',
                            )}
                            data-testid="review-case"
                        >
                            {isSelected && hasTrouble && <span className="size-2 rounded-pill bg-warn" role="img" aria-label="Did not work" />}
                            {row.name}
                        </button>
                    );
                })}
                {isPicking && (
                    <span className="inline-flex h-7 shrink-0 items-center gap-1.5 text-[12.5px] text-muted" role="status" data-testid="review-cases-picking">
                        <Loader2 size={13} className="animate-spin motion-reduce:animate-none" aria-hidden />
                        Yak picks the cases
                    </span>
                )}
                {state.ownRequests.map((request) => (
                    <span key={request.setId} className="inline-flex h-7 max-w-full shrink-0 items-center gap-1.5 rounded-control border border-hair bg-panel px-2.5 text-[12.5px] text-muted max-sm:h-9 max-sm:rounded-pill" title={request.error ?? request.request}>
                        {request.state === 'picking' ? <Loader2 size={13} className="animate-spin motion-reduce:animate-none" aria-label="Yak makes this case" /> : <span className="size-2 rounded-pill bg-fail" aria-hidden />}
                        <span className="max-w-48 truncate">{request.request}</span>
                        <button type="button" onClick={() => app.forget(request.setId)} aria-label={`Remove "${request.request}"`} className="cursor-pointer text-faint hover:text-body"><X size={13} aria-hidden /></button>
                    </span>
                ))}
                <button type="button" aria-expanded={isWriting} aria-label="Describe your own case" title="Describe your own case" onClick={() => setIsWriting(!isWriting)} className="inline-flex size-7 shrink-0 cursor-pointer items-center justify-center rounded-control border border-hair bg-panel text-muted hover:bg-panel-2 hover:text-body max-sm:size-9 max-sm:rounded-pill" data-testid="review-case-add">
                    <Plus size={14} aria-hidden />
                </button>
            </div>

            {state.ownRequests.filter((request) => request.state === 'failed').map((request) => (
                <p key={request.setId} className="text-[12.5px] break-words text-body" role="status">Yak could not make "{request.request}". <span className="text-muted">{request.error}</span></p>
            ))}
            {state.picking.state === 'failed' && (
                <p className="text-[12.5px] break-words text-body" data-testid="review-cases-failed">
                    Yak found no case that works. <span className="text-muted">{state.picking.error}</span>{' '}
                    <button type="button" className={LINK} disabled={app.pending !== null} onClick={app.pickAgain}>Try again</button>
                </p>
            )}
            {copy?.hadShell === true && state.cases.length > 0 && (
                <p className="m-0 text-[12.5px] text-muted" data-testid="review-cases-clean-data">
                    A case starts with clean data, so what you changed in the terminal goes away{copy.startsOver && app.openShells > 0 ? ' and your open shells end' : ''}.
                </p>
            )}
            {isWriting && <OwnCase app={app} onClose={() => setIsWriting(false)} />}

            <div className="flex items-center gap-x-4 gap-y-1 text-[12.5px] text-muted max-sm:overflow-x-auto sm:flex-wrap">
                <span className="inline-flex shrink-0 items-center gap-1.5 sm:mr-auto" title="Your own copy. Nobody else sees it.">
                    <Database size={13} aria-hidden />
                    <span className="max-sm:sr-only">Your own copy. Nobody else sees it.</span>
                </span>
                {onWatchVideo !== undefined && <button type="button" className={LINK} onClick={onWatchVideo}>Watch it in the video</button>}
                {state.cases.length > 0 && <button type="button" className={LINK} aria-expanded={showsWhy} onClick={() => setShowsWhy(!showsWhy)}>{showsWhy ? 'Hide' : 'Why these cases?'}</button>}
                {selected !== null && <button type="button" className={LINK} aria-expanded={showsRan} onClick={() => setShowsRan(!showsRan)}>{showsRan ? 'Hide what Yak ran' : 'Show what Yak ran'}</button>}
            </div>

            {showsWhy && (
                <div className="rounded-card border border-hair bg-panel px-3.5 py-2.5 text-[12.5px]" data-testid="review-cases-why">
                    <p className="text-muted">Yak picks the cases when it reviews the pull request, and again after new commits. It reads the issue with its comments, the description, the code and the tests.</p>
                    <ul>
                        {state.cases.map((row) => (
                            <li key={`${row.setId}:${row.key}`} className="flex flex-wrap items-start gap-x-4 gap-y-0.5 border-t border-hair py-2 first:mt-2 last:pb-0">
                                <span className="w-40 shrink-0 font-medium text-body">{row.name}</span>
                                <span className="min-w-40 flex-1 text-body">
                                    {row.isOwn && row.reason === '' ? 'You asked for this.' : row.reason}
                                    {row.standIns.length > 0 && <span className="block text-muted">Not real here: {row.standIns.join(', ')}.</span>}
                                </span>
                                {row.source !== null && (
                                    <button type="button" title={row.source.quote || undefined} onClick={() => onOpenPlace(row.source!.place)} className="cursor-pointer rounded-pill bg-panel-2 px-2 py-0.5 text-[12px] font-medium text-muted hover:text-body">
                                        {sourceLabel(row.source.place)}
                                    </button>
                                )}
                            </li>
                        ))}
                    </ul>
                </div>
            )}
            {showsRan && selected !== null && <WhatYakRan commands={commandsOf(selected, copy)} />}
            {showsRan && selected !== null && copy?.state === 'running' && <CopyOutput key={side} app={app} side={side} copy={copy} />}
        </div>
    );
}

function OwnCase({ app, onClose }: { app: ReviewApp; onClose: () => void }) {
    const [words, setWords] = useState('');
    const canSend = words.trim() !== '' && app.pending !== 'request' && app.isOnline;
    const send = async (): Promise<void> => {
        if (canSend && (await app.request(words.trim()))) {
            onClose();
        }
    };

    return (
        <form className="flex flex-col gap-2" onSubmit={(event) => { event.preventDefault(); void send(); }}>
            <Textarea
                autoFocus
                rows={2}
                maxLength={1000}
                value={words}
                aria-label="Your own case"
                placeholder="Describe the case, for example: an order with 200 lines"
                onChange={(event) => setWords(event.target.value)}
                onKeyDown={(event) => {
                    if (event.key === 'Escape') {
                        onClose();
                    } else if (event.key === 'Enter' && !event.shiftKey && !event.nativeEvent.isComposing) {
                        event.preventDefault();
                        void send();
                    }
                }}
            />
            <div className="flex items-center gap-2">
                <Button type="submit" variant="primary" className="h-7" pending={app.pending === 'request'} disabled={!canSend}>Make this case</Button>
                <Button type="button" variant="secondary" className="h-7" onClick={onClose}>Cancel</Button>
                <span className="text-[12px] text-muted">Only you see it.</span>
            </div>
        </form>
    );
}
