import { Button } from '@geocodio/console-ui';
import type { ApiEndpoint, ApiEndpointsResponse } from '@/types/api-requests';

type Props = {
    endpoints: ApiEndpointsResponse | null;
    path: string;
    /** The list is for a request that has none yet; the sentence about an unknown path shows for every request. */
    isListed: boolean;
    isKnown: boolean;
    hintsFrom: string | null;
    canAskYak: boolean;
    onAskYak: () => void;
    onPick: (endpoint: ApiEndpoint) => void;
};

/** The endpoints of the OpenAPI file that fit the typed path, those changed in this thread first. */
export function EndpointSuggestions({ endpoints, path, isListed, isKnown, hintsFrom, canAskYak, onAskYak, onPick }: Props) {
    if (endpoints === null) {
        return null;
    }

    if (endpoints.state === 'none') {
        return isListed ? (
            <div className="flex flex-wrap items-center gap-3 px-3 py-2 text-[12.5px] text-muted" data-testid="api-endpoint-suggestions">
                <span>No OpenAPI file on this branch, so there are no suggestions.</span>
                {canAskYak && (
                    <Button variant="secondary" onClick={onAskYak}>
                        Ask Yak to add it
                    </Button>
                )}
            </div>
        ) : null;
    }

    if (endpoints.state === 'invalid' || endpoints.state === 'asleep') {
        return isListed ? (
            <p className="px-3 py-2 text-[12.5px] text-muted" data-testid="api-endpoint-suggestions">
                {endpoints.state === 'asleep' ? 'The sandbox is asleep, so there are no suggestions. Send a request to wake it.' : (endpoints.error ?? 'The OpenAPI file could not be read.')}
            </p>
        ) : null;
    }

    const needle = path.trim().toLowerCase();
    const fits = endpoints.endpoints.filter((endpoint) => needle === '' || endpoint.path.toLowerCase().includes(needle));
    const sorted = [...fits.filter((endpoint) => endpoint.isChanged === true), ...fits.filter((endpoint) => endpoint.isChanged !== true)];

    return (
        <div className="flex flex-col gap-1 px-3 py-2" data-testid="api-endpoint-suggestions">
            {isListed &&
                sorted.map((endpoint) => (
                    <button key={`${endpoint.method} ${endpoint.path}`} type="button" onClick={() => onPick(endpoint)} className="flex cursor-pointer items-baseline gap-3 rounded-chip px-2 py-1 text-left hover:bg-panel-2">
                        <span className="shrink-0 font-mono text-[12.5px] text-body">
                            {endpoint.method} {endpoint.path}
                        </span>
                        <span className="min-w-0 flex-1 truncate text-[12px] text-muted">{endpoint.summary}</span>
                        {endpoint.isChanged === true && <span className="shrink-0 text-[11.5px] text-accent-text">Changed in this thread</span>}
                    </button>
                ))}
            {isListed && endpoints.isCut && <p className="text-[12px] text-muted">The OpenAPI file has more endpoints than shown.</p>}
            {path !== '' && !isKnown && <p className="text-[12.5px] text-muted">No endpoint named {path}. It will be sent as typed.</p>}
            {hintsFrom !== null && <p className="text-[12.5px] text-muted">Hints are from {hintsFrom}.</p>}
        </div>
    );
}
