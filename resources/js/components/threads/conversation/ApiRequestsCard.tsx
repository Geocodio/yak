import { cn } from '@geocodio/console-ui';
import { Check, ChevronRight, Minus } from 'lucide-react';
import { useEffect, useState } from 'react';
import { show } from '@/routes/threads/api-requests';
import { cardSummary, cardTitle, comparisonText, differenceOf, gaveExpectedStatus, shownText } from '@/threads/api-requests/requestsCard';
import { useOpenApiRequest } from '@/threads/panels/preview/requests/OpenApiRequestContext';
import type { ApiRequestsCardData } from '@/types/thread-events';

/** The ids of the card's requests that no longer exist: a deleted request leaves its line in place, without a link. */
function useDeletedRequests(threadId: string, requestIds: string[], version: number): Set<string> {
    const [deleted, setDeleted] = useState<Set<string>>(new Set());
    const key = requestIds.join(',');

    useEffect(() => {
        let isCurrent = true;

        Promise.all(
            requestIds.map((requestId) =>
                fetch(show.url([threadId, requestId]), { credentials: 'same-origin', headers: { Accept: 'application/json' } })
                    .then((response) => (response.status === 404 ? requestId : null))
                    .catch(() => null),
            ),
        ).then((gone) => isCurrent && setDeleted(new Set(gone.filter((id): id is string => id !== null))));

        return () => {
            isCurrent = false;
        };
    }, [threadId, key, version]);

    return deleted;
}

/**
 * The API requests Claude sent and kept in one turn, with each status against the status it expected. A click opens
 * the request in Preview on Requests; the line about an earlier response opens Compare. Every word comes from Yak's rows.
 */
export function ApiRequestsCard({ card, threadId, version = 0 }: { card: ApiRequestsCardData; threadId: string; version?: number }) {
    const open = useOpenApiRequest();
    const deleted = useDeletedRequests(threadId, card.lines.map((line) => line.requestId), version);

    return (
        <div className="ml-9 overflow-hidden rounded-card border border-hair bg-panel text-[13px]" data-testid="api-requests-card">
            <div className="flex items-center justify-between gap-3 border-b border-hair px-3 py-2.5">
                <strong className="font-semibold text-body" data-testid="api-requests-title">{cardTitle(card.lines.length)}</strong>
                <span className={cn('text-[12.5px]', card.isStale ? 'text-warn' : 'text-muted')} data-testid="api-requests-summary">{cardSummary(card.lines, card.isStale)}</span>
            </div>
            <ul>
                {card.lines.map((line) => {
                    const isDeleted = deleted.has(line.requestId);
                    const difference = differenceOf(line);
                    const isExpected = gaveExpectedStatus(line);
                    const head = (
                        <>
                            {isExpected ? <Check size={14} className="shrink-0 text-ok" role="img" aria-label="As expected" /> : <Minus size={14} className="shrink-0 text-warn" role="img" aria-label="Not as expected" />}
                            <span className="min-w-0 flex-1 truncate">{line.name}</span>
                            <span className="font-mono text-[12px] text-muted" data-testid="api-requests-status">{line.status ?? line.state}</span>
                            {!isDeleted && <ChevronRight size={14} aria-hidden className="shrink-0 text-muted" />}
                        </>
                    );

                    return (
                        <li key={line.requestId} className="border-b border-hair last:border-b-0" data-testid={`api-requests-line-${line.requestId}`} data-deleted={isDeleted}>
                            {isDeleted ? (
                                <div className="flex w-full items-center gap-2.5 px-3 py-2 text-muted" data-testid="api-requests-deleted">{head}</div>
                            ) : (
                                <button type="button" className="flex w-full cursor-pointer items-center gap-2.5 px-3 py-2 text-left hover:bg-panel-2" onClick={() => open(line.requestId, line.responseId, threadId)}>
                                    {head}
                                </button>
                            )}
                            {(difference !== null || line.shows.length > 0 || isDeleted || line.comparison !== null) && (
                                <div className="flex flex-col gap-0.5 px-3 pb-2 pl-[34px] text-[12px] text-muted">
                                    {isDeleted && <span>This request was deleted.</span>}
                                    {difference !== null && <span data-testid="api-requests-difference">{difference}</span>}
                                    {line.shows.map((shown) => (
                                        <span key={shown.path} className="break-words font-mono text-[11.5px]" data-testid="api-requests-shown">{shownText(shown)}</span>
                                    ))}
                                    {line.comparison !== null && !isDeleted && (
                                        <button type="button" className="w-fit cursor-pointer text-left text-body underline decoration-hair underline-offset-2" data-testid="api-requests-compare" onClick={() => open(line.requestId, line.responseId, threadId, true)}>
                                            {comparisonText(line.comparison)}
                                        </button>
                                    )}
                                </div>
                            )}
                        </li>
                    );
                })}
            </ul>
        </div>
    );
}
