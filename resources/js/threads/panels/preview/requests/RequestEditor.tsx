import { useEffect, useMemo, useState } from 'react';
import { cn } from '@geocodio/console-ui';
import { KeyRound } from 'lucide-react';
import type { ApiDraft } from '@/threads/api-requests/draft';
import { endpointFor } from '@/threads/api-requests/endpointMatch';
import { pathParameters, withSplitPath } from '@/threads/api-requests/requestPath';
import type { ApiEndpoint, ApiEndpointsResponse, ApiRequestItem, ApiRow, ApiTestKeyItem } from '@/types/api-requests';
import { AddressBar } from './AddressBar';
import { BodyEditor, withBodyType } from './BodyEditor';
import { EndpointSuggestions } from './EndpointSuggestions';
import { KeyChoice } from './KeyChoice';
import { ParameterRows } from './ParameterRows';

type Tab = 'parameters' | 'headers' | 'body';

type Props = {
    /** Null for a request that was not sent yet. */
    request: ApiRequestItem | null;
    draft: ApiDraft;
    isChanged: boolean;
    /** The person made this request, so its name can change and a changed send is another send of it. */
    isOwn: boolean;
    keys: ApiTestKeyItem[] | null;
    /** The app's host, shown greyed in the address field. */
    host: string | null;
    endpoints: ApiEndpointsResponse | null;
    pathValues: Record<string, string>;
    curlHost: string | null;
    problem: string | null;
    dataNotice: string | null;
    isSending: boolean;
    isClosed: boolean;
    /** The request this one was sent with is still being read. */
    isLoading: boolean;
    /** The status of the shown response; a key is not offered anew next to a 401 or a 403. */
    shownStatus: number | null;
    /** The sentence of the latest send when its test key could not be made. */
    keyFailure: string | null;
    canAskYak: boolean;
    onEdit: (change: (draft: ApiDraft) => ApiDraft) => void;
    onPathValues: (values: Record<string, string>) => void;
    onDiscard: () => void;
    onSend: () => void;
    onRename: (name: string) => void;
    onOpenSource: () => void;
    onMakeNewKeys: () => void;
    onAskYak: () => void;
    onPasteCurl: (text: string) => boolean;
};

const tabs: { id: Tab; label: string }[] = [
    { id: 'parameters', label: 'Parameters' },
    { id: 'headers', label: 'Headers and key' },
    { id: 'body', label: 'Body' },
];

/** The method list of a request that carries a body opens on it. */
const opensOnBody = (method: string) => ['POST', 'PUT', 'PATCH'].includes(method);

export function RequestEditor(props: Props) {
    const { request, draft, isChanged, isOwn, keys, endpoints, pathValues, curlHost, problem, dataNotice, isSending, isClosed, isLoading, host, shownStatus, keyFailure, canAskYak, onEdit } = props;
    const isNew = request === null;
    const [tab, setTab] = useState<Tab>(opensOnBody(draft.method) && !isNew ? 'body' : 'parameters');
    const match = useMemo(() => {
        if (endpoints?.state !== 'ready') {
            return null;
        }

        return endpointFor(draft.path, endpoints.endpoints.filter((endpoint) => endpoint.method === draft.method)) ?? endpointFor(draft.path, endpoints.endpoints);
    }, [endpoints, draft.path, draft.method]);
    const endpoint = match?.endpoint ?? null;
    const inPath = pathParameters(draft.path);

    // A new request starts from the first named example of its endpoint.
    useEffect(() => {
        const example = endpoint?.bodyExamples[0];

        // A body belongs to the method of its endpoint: a GET path that a POST shares starts no body.
        if (isNew && example !== undefined && endpoint?.method === draft.method && draft.body === '') {
            onEdit((current) => ({ ...current, body: example.value, headers: withBodyType(current.headers, 'json') }));
        }
        // Only a change of endpoint starts a body, never an edit of the body.
    // oxlint-disable-next-line react-hooks/exhaustive-deps -- only a change of endpoint starts a body, never an edit of the body
    }, [endpoint?.method, endpoint?.path, draft.method]);

    // The typed text stays the path while it is typed; its query string becomes parameter rows on blur and on send.
    const setPath = (typed: string) => onEdit((current) => ({ ...current, path: typed }));
    const splitTypedPath = () => onEdit(withSplitPath);
    const pick = (chosen: ApiEndpoint) => {
        onEdit((current) => ({
            ...current,
            method: chosen.method,
            path: chosen.path,
            parameters: chosen.parameters.filter((parameter) => parameter.in === 'query' && (parameter.isRequired || parameter.isChanged === true)).map((parameter): ApiRow => ({ name: parameter.name, value: '', isOn: parameter.isRequired })),
            body: chosen.bodyExamples[0]?.value ?? '',
            headers: chosen.bodyExamples.length > 0 ? withBodyType(current.headers, 'json') : current.headers,
        }));
        setTab(opensOnBody(chosen.method) ? 'body' : 'parameters');
    };
    // The editor reports the body again when the request it shows finishes loading: the same text is no edit.
    const setBody = (body: string) =>
        onEdit((current) => (body === current.body ? current : { ...current, body, headers: body !== '' && !current.headers.some((row) => row.name.toLowerCase() === 'content-type') ? withBodyType(current.headers, 'json') : current.headers }));

    return (
        <form
            onSubmit={(event) => {
                event.preventDefault();
                props.onSend();
            }}
            className="flex shrink-0 flex-col border-b border-hair"
            data-testid="api-editor"
        >
            <fieldset disabled={isLoading} className="contents">
                <div className="flex flex-wrap items-baseline gap-x-3 gap-y-1 px-3 pt-3">
                    {isNew ? (
                        <h2 className="text-[14px] font-medium text-body">New request</h2>
                    ) : isOwn ? (
                        <input
                            key={`${request.id}:${request.name}`}
                            aria-label="Request name"
                            defaultValue={request.name}
                            onBlur={(event) => event.target.value.trim() !== '' && event.target.value !== request.name && props.onRename(event.target.value.trim())}
                            // Enter commits the name and sends nothing.
                            onKeyDown={(event) => {
                                if (event.key === 'Enter') {
                                    event.preventDefault();
                                    event.currentTarget.blur();
                                }
                            }}
                            className="min-w-0 max-w-full rounded-chip bg-transparent text-[14px] font-medium text-body outline-none hover:bg-panel-2 focus:bg-panel-2"
                        />
                    ) : (
                        <h2 className="text-[14px] font-medium text-body">{request.name}</h2>
                    )}
                    {!isNew && (
                        <span className="text-[12px] text-muted" data-testid="api-request-origin">
                            {request.sourceRequestId !== null && request.sourceName !== null ? (
                                <>
                                    Changed from{' '}
                                    <button type="button" onClick={props.onOpenSource} data-testid="api-source-link" className="cursor-pointer text-accent-text hover:underline">
                                        {request.sourceName}
                                    </button>
                                </>
                            ) : request.createdBy === 'yak' ? (
                                'Sent by Yak'
                            ) : (
                                'Only in this thread'
                            )}
                        </span>
                    )}
                </div>
                {dataNotice !== null && <p className="px-3 pt-2 text-[12.5px] text-muted">{dataNotice}</p>}

                <AddressBar
                    method={draft.method}
                    path={draft.path}
                    host={host}
                    isNew={isNew}
                    isSending={isSending}
                    isDisabled={isClosed}
                    onMethod={(method) => onEdit((current) => ({ ...current, method }))}
                    onPath={setPath}
                    onPathBlur={splitTypedPath}
                    onPaste={props.onPasteCurl}
                />
                {curlHost !== null && <p className="px-3 pt-1.5 text-[12.5px] text-muted">Sent to this thread&apos;s app instead of {curlHost}.</p>}
                <EndpointSuggestions endpoints={endpoints} path={draft.path} isListed={isNew} isKnown={endpoint !== null} hintsFrom={match?.hintsFrom ?? null} canAskYak={canAskYak} onAskYak={props.onAskYak} onPick={pick} />
                {problem !== null && (
                    <p role="alert" className="px-3 pt-1.5 text-[12.5px] text-fail">
                        {problem}
                    </p>
                )}
                {isChanged && (
                    <div className="mx-3 mt-2 flex flex-wrap items-center gap-3 rounded-chip bg-panel-2 px-2.5 py-1.5 text-[12.5px] text-body" data-testid="api-changed">
                        {!isOwn && request !== null && <span>Sending this makes your own copy. {request.createdBy === 'yak' ? "Yak's" : `${request.createdByUser?.name ?? 'The other person'}'s`} request stays as it was.</span>}
                        {isOwn && <span>This request has changes that are not sent.</span>}
                        <button type="button" onClick={props.onDiscard} className="cursor-pointer text-accent-text hover:underline">
                            Discard changes
                        </button>
                    </div>
                )}

                <div
                    role="tablist"
                    aria-label="Request parts"
                    className="mt-2 flex gap-1 border-b border-hair px-3"
                    onKeyDown={(event) => {
                        const step = event.key === 'ArrowRight' ? 1 : event.key === 'ArrowLeft' ? -1 : 0;

                        if (step !== 0) {
                            event.preventDefault();
                            const next = tabs[(tabs.findIndex((candidate) => candidate.id === tab) + step + tabs.length) % tabs.length].id;
                            setTab(next);
                            document.getElementById(`api-tab-${next}`)?.focus();
                        }
                    }}
                >
                    {tabs.map(({ id, label }) => (
                        <button
                            key={id}
                            id={`api-tab-${id}`}
                            type="button"
                            role="tab"
                            aria-selected={tab === id}
                            aria-controls="api-tabpanel"
                            tabIndex={tab === id ? 0 : -1}
                            onClick={() => setTab(id)}
                            data-testid={`api-tab-${id}`}
                            className={cn('-mb-px inline-flex cursor-pointer items-center gap-1.5 border-b-2 px-2 py-1.5 text-[12.5px]', tab === id ? 'border-accent text-body' : 'border-transparent text-muted hover:text-body')}
                        >
                            {label}
                            {id === 'headers' && draft.keyLabel !== null && (
                                <span className="inline-flex items-center gap-1 rounded-pill bg-panel-2 px-1.5 text-[12px] text-body" data-testid="api-key-chip">
                                    <KeyRound size={11} aria-hidden="true" />
                                    {draft.keyLabel}
                                </span>
                            )}
                        </button>
                    ))}
                </div>

                <div role="tabpanel" id="api-tabpanel" aria-labelledby={`api-tab-${tab}`}>
                    {tab === 'parameters' && (
                        <>
                            {inPath.length > 0 && (
                                <div className="flex flex-col gap-1.5 border-b border-hair p-3">
                                    {inPath.map((name) => (
                                        <label key={name} className="flex items-center gap-2 text-[12.5px] text-muted">
                                            <span className="w-36 shrink-0 font-mono text-body">{name}</span>
                                            <input
                                                value={pathValues[name] ?? ''}
                                                onChange={(event) => props.onPathValues({ ...pathValues, [name]: event.target.value })}
                                                aria-label={`${name} value`}
                                                placeholder="In the path"
                                                spellCheck={false}
                                                className="min-w-0 flex-1 rounded-control border border-hair bg-app px-2 py-1 font-mono text-[12.5px] text-body outline-none"
                                            />
                                        </label>
                                    ))}
                                </div>
                            )}
                            <ParameterRows kind="parameter" rows={draft.parameters} endpoint={endpoint} onChange={(parameters) => onEdit((current) => ({ ...current, parameters }))} />
                        </>
                    )}
                    {tab === 'headers' && (
                        <>
                            <KeyChoice
                                keys={keys}
                                keyLabel={draft.keyLabel}
                                failure={keyFailure}
                                onChange={(keyLabel) => onEdit((current) => ({ ...current, keyLabel }))}
                                canMakeNewKeys={shownStatus !== 401 && shownStatus !== 403}
                                onMakeNewKeys={props.onMakeNewKeys}
                            />
                            <ParameterRows kind="header" rows={draft.headers} onChange={(headers) => onEdit((current) => ({ ...current, headers }))} />
                        </>
                    )}
                    {tab === 'body' && <BodyEditor body={draft.body} headers={draft.headers} endpoint={endpoint} onBody={setBody} onType={(type) => onEdit((current) => ({ ...current, headers: withBodyType(current.headers, type) }))} />}
                </div>
            </fieldset>
        </form>
    );
}
