import { useEffect, useState } from 'react';
import { announce, sizeWords, stateWords, type ResponseContext } from '@/threads/api-requests/responseWords';
import type { ApiRequestItem, ApiResponseBody, ApiResponseItem } from '@/types/api-requests';

type Props = {
    request: ApiRequestItem;
    response: ApiResponseItem;
    context: ResponseContext;
    isChanged: boolean;
    loadBody: (responseId: string) => Promise<ApiResponseBody>;
    onPick: (responseId: string) => void;
};

/** The shown response as plain text: status, a menu of earlier sends and the body. The response view replaces this component. */
export function ResponsePlaceholder({ request, response, context, isChanged, loadBody, onPick }: Props) {
    const [body, setBody] = useState<ApiResponseBody | null>(null);
    const hasBody = response.hasBody && (response.state === 'answered' || response.state === 'failed');

    useEffect(() => {
        setBody(null);

        if (!hasBody) {
            return;
        }

        let isCurrent = true;
        loadBody(response.id)
            .then((loaded) => isCurrent && setBody(loaded))
            .catch(() => undefined);

        return () => {
            isCurrent = false;
        };
        // The body is read again only for another response.
    }, [response.id, hasBody]);

    const words = stateWords(response, request, context);

    return (
        <div className="flex min-h-0 flex-1 flex-col gap-2 p-3" data-testid="api-response">
            <div className="flex flex-wrap items-center gap-2 text-[12.5px]">
                <span role="status" className="font-mono font-medium text-body" data-testid="api-response-status">
                    {response.state === 'answered' ? `${announce(response)}, ${sizeWords(response.bodyBytes)}` : response.state}
                </span>
                <select
                    aria-label="Response shown"
                    value={response.id}
                    disabled={isChanged}
                    onChange={(event) => onPick(event.target.value)}
                    className="ml-auto rounded-control border border-hair bg-app px-1.5 py-0.5 text-[12px] text-body disabled:opacity-50"
                >
                    {request.responses.map((candidate) => (
                        <option key={candidate.id} value={candidate.id}>
                            {candidate.sentBy === 'yak' ? 'Yak' : (candidate.sentByUser?.name ?? 'You')} · {candidate.status ?? candidate.state}
                        </option>
                    ))}
                </select>
            </div>
            {isChanged && (
                <p role="status" className="text-[12.5px] text-muted">
                    This response is from before your changes. Send the request to update it.
                </p>
            )}
            {words.text !== '' && <p className="text-[12.5px] text-muted">{words.text}</p>}
            {hasBody && (
                <pre role="region" tabIndex={0} aria-label="Response body" className={`min-h-0 flex-1 overflow-auto whitespace-pre-wrap break-words rounded-chip border border-hair bg-app p-2 font-mono text-[12px] text-body ${isChanged || words.isStale ? 'opacity-50' : ''}`} data-testid="api-response-body">
                    {body?.body ?? ''}
                </pre>
            )}
        </div>
    );
}
