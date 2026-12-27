import { Braces } from 'lucide-react';
import { usePage } from '@inertiajs/react';
import { toast } from '@geocodio/console-ui';
import { useEffect, useMemo, useRef, useState } from 'react';
import { draftOf, isChanged, readDrafts, writeDrafts, type ApiDraft } from '@/threads/api-requests/draft';
import { announce, isKeyFailure, stateWords } from '@/threads/api-requests/responseWords';
import { curlFor, parseCurl } from '@/threads/api-requests/curlCommand';
import { fillPath, pathParameters, withSplitPath } from '@/threads/api-requests/requestPath';
import type { PanelProps } from '@/threads/panels';
import type { SharedProps } from '@/types/shared';
import type { ThreadData } from '@/types/threads';
import type { ApiExactRequest, ApiRequestItem, ApiResponseBody } from '@/types/api-requests';
import { NEW_REQUEST, RequestList } from './RequestList';
import { RequestEditor } from './RequestEditor';
import { ResponseView } from './ResponseView';
import { SendingState, ThreadNotice } from './SendingState';
import { useApiRequests } from './useApiRequests';

type Props = {
    thread: ThreadData;
    /** The thread whose requests these are: the page's own, or a sub-thread's. */
    targetThreadId: string;
    canDrive: boolean;
    notes?: PanelProps['notes'];
    /** A request to open, such as the one a card in the conversation points to. */
    openRequestId?: string | null;
    /** The response of that request to show, such as the one a note points to. */
    openResponseId?: string | null;
    /** Opens the shown response on Compare with this earlier response, as the line about the change on a card does. */
    openCompareWithId?: string | null;
    /** Changes each time something asks for a request, so that asking for the same one again selects it again. */
    openToken?: number;
    follow?: PanelProps['follow'];
    /** The app of the sandbox whose requests are shown and that receives them. */
    appName: string;
    /** The host of that app, greyed in front of the path. */
    host?: string | null;
    /** How many `api_requests.changed` events arrived; the list is read again when it changes. */
    version: number;
    /** Puts a message into the composer for the person to send; nothing is sent. */
    onAskYak?: (message: string) => void;
};

const askYakToAddOpenApi = 'This repository has no OpenAPI file. Add one that describes the API, and name it under api.openapi in .yak/preview.yml if it is not in the root, docs/ or resources/. The request panel uses it to suggest endpoints and parameters.';

const without = (drafts: Record<string, ApiDraft>, key: string): Record<string, ApiDraft> => Object.fromEntries(Object.entries(drafts).filter(([name]) => name !== key));

/** A request with nothing in it. */
const blankDraft = (keyLabel: string | null): ApiDraft => ({ method: 'GET', path: '', parameters: [], headers: [], body: '', keyLabel });

/** The first sentence that stops a send, or null. */
function blockedBecause(draft: ApiDraft, pathValues: Record<string, string>, keys: { label: string }[] | null): string | null {
    if (draft.path.trim() === '') {
        return 'Type a path first.';
    }

    const empty = pathParameters(draft.path).find((name) => (pathValues[name] ?? '').trim() === '');

    if (empty !== undefined) {
        return `Fill in ${empty}.`;
    }

    if (draft.keyLabel !== null && keys !== null && !keys.some((key) => key.label === draft.keyLabel)) {
        return `This branch has no key named ${draft.keyLabel}.`;
    }

    return null;
}

export function RequestsView({ thread, targetThreadId, canDrive, notes, openRequestId = null, openResponseId = null, openCompareWithId = null, openToken = 0, appName, host = null, version, onAskYak }: Props) {
    const meId = usePage<SharedProps>().props.auth.user?.id ?? null;
    const api = useApiRequests(targetThreadId, version, appName);
    const requests = useMemo(() => api.requests.filter((request) => request.app === appName), [api.requests, appName]);
    const defaultKey = api.meta?.keys?.[0]?.label ?? null;
    const [drafts, setDrafts] = useState<Record<string, ApiDraft>>(() => readDrafts(targetThreadId));
    const [chosenId, setChosenId] = useState<string | null>(openRequestId);
    const [compareWithId, setCompareWithId] = useState<string | null>(openCompareWithId);
    const [chosenResponseId, setChosenResponseId] = useState<string | null>(null);
    const [pathValues, setPathValues] = useState<Record<string, string>>({});
    const [curlHost, setCurlHost] = useState<string | null>(null);
    const [problem, setProblem] = useState<string | null>(null);
    const [isSending, setIsSending] = useState(false);
    const [exacts, setExacts] = useState<Record<string, ApiExactRequest | null>>({});
    // The request that could not be read, and how often it was tried, so that Retry reads it again.
    const [failedExactKey, setFailedExactKey] = useState<string | null>(null);
    const [loadAttempt, setLoadAttempt] = useState(0);
    const lastExact = useRef<Record<string, ApiExactRequest>>({});
    const isInFlight = useRef(false);
    const sendKey = useRef<{ signature: string; key: string } | null>(null);
    // Counts the sends that were marked as sent from this tab, so that the list is looked at again for a result that already arrived.
    const [sentCount, setSentCount] = useState(0);
    const [announcement, setAnnouncement] = useState<{ id: string; text: string } | null>(null);
    const sentHere = useRef(new Set<string>());
    const bodies = useRef(new Map<string, Promise<ApiResponseBody>>());

    // Yak's requests come first, as in the list.
    const firstRequest = requests.find((request) => request.createdBy === 'yak') ?? requests[0];
    // A request that something asked for and that is not in the list was deleted: it is said so, and another request is not shown in its place.
    const isOpenedRequestMissing = chosenId !== null && chosenId === openRequestId && !requests.some((request) => request.id === chosenId);
    const selectedId = isOpenedRequestMissing ? '' : chosenId !== null && (chosenId === NEW_REQUEST || requests.some((request) => request.id === chosenId)) ? chosenId : (firstRequest?.id ?? NEW_REQUEST);
    const isNew = selectedId === NEW_REQUEST;
    const selected: ApiRequestItem | null = isNew ? null : (requests.find((request) => request.id === selectedId) ?? null);
    const shown = selected === null ? null : (selected.responses.find((response) => response.id === chosenResponseId) ?? selected.responses[0] ?? null);
    const exactKey = selected !== null && shown !== null ? `${selected.id}:${shown.id}` : null;
    const base = exactKey === null || selected === null ? null : (exacts[exactKey] ?? lastExact.current[selected.id] ?? null);

    // Only a response that this tab sent is announced, once, when it reaches a final state: not picking another request or response, not what others send.
    useEffect(() => {
        for (const request of requests) {
            for (const response of request.responses) {
                if (!sentHere.current.has(response.id) || !['answered', 'failed', 'canceled'].includes(response.state)) {
                    continue;
                }

                sentHere.current.delete(response.id);
                setAnnouncement({ id: response.id, text: response.state === 'answered' ? announce(response) : stateWords(response, { threadFingerprint: null, isTurnRunning: false }).text });
            }
        }
    }, [requests, sentCount]);

    useEffect(() => writeDrafts(targetThreadId, drafts), [targetThreadId, drafts]);

    // A card or a note that opens a request, or one of its responses, while this view is shown selects it.
    useEffect(() => {
        if (openRequestId !== null) {
            setChosenId(openRequestId);
            setChosenResponseId(openResponseId);
            setCompareWithId(openCompareWithId);
        }
    // oxlint-disable-next-line react-hooks/exhaustive-deps -- selects again only for a new open request, not when its response ids change
    }, [openRequestId, openToken]);

    useEffect(() => {
        if (selected === null || shown === null || exactKey === null || exactKey in exacts) {
            return;
        }

        let isCurrent = true;
        setFailedExactKey(null);
        api.loadRequest(selected.id, shown.id)
            .then((detail) => {
                if (isCurrent && detail.response !== null) {
                    lastExact.current[selected.id] = detail.response;
                    setExacts((current) => ({ ...current, [exactKey]: detail.response }));
                }
            })
            .catch(() => isCurrent && setFailedExactKey(exactKey));

        return () => {
            isCurrent = false;
        };
        // A request is read once for each response that is shown, and again after a failure when a person asks.
    // oxlint-disable-next-line react-hooks/exhaustive-deps -- keyed on the shown request and response; api is new every render
    }, [exactKey, loadAttempt]);

    // Another request starts with nothing carried over from the last one.
    useEffect(() => {
        setPathValues({});
        setCurlHost(null);
        setProblem(null);
    }, [selectedId]);

    const fallback: ApiDraft = selected === null ? blankDraft(defaultKey) : { ...blankDraft(null), method: selected.method, path: selected.path };
    const baseDraft = useMemo(() => (base === null ? null : draftOf(base)), [base]);
    const draft = drafts[selectedId] ?? baseDraft ?? fallback;
    // A request's fields are not editable until the request it was sent with has loaded: a draft needs it to know what changed.
    const isBaseLoading = !isNew && shown !== null && base === null;
    const hasLoadFailed = isBaseLoading && failedExactKey === exactKey;
    const hasChanges = !isNew && drafts[selectedId] !== undefined;
    const isOwn = selected !== null && selected.createdBy === 'person' && selected.createdByUser?.id === meId;
    // A send cannot go out from a closed thread, a removed sandbox or a person's computer.
    const canSend = !['closed', 'not_created', 'not_started', 'create_failed', 'destroyed', 'local_machine'].includes(thread.preview.state);

    const edit = (change: (current: ApiDraft) => ApiDraft) => {
        if (isBaseLoading) {
            return;
        }

        const next = change(draft);
        setProblem(null);
        setDrafts((current) => (!isNew && base !== null && !isChanged(next, base) ? without(current, selectedId) : { ...without(current, selectedId), [selectedId]: next }));
    };
    const open = (id: string) => {
        setChosenId(id);
        setChosenResponseId(null);
    };
    const startNew = () => {
        setDrafts((current) => (NEW_REQUEST in current ? current : { ...current, [NEW_REQUEST]: blankDraft(defaultKey) }));
        open(NEW_REQUEST);
    };
    const isUnsent = (requestId: string) => drafts[requestId] !== undefined;

    /** Sends the fields that are shown, or, for Send again, the request of the shown response as it was sent. */
    const send = async (again: ApiDraft | null = null) => {
        // The fields hold only a fallback until the exact request has loaded, so a send waits for it; Send again carries its own.
        if (isInFlight.current || !canSend || (again === null && isBaseLoading)) {
            return;
        }

        const sendDraft = again ?? withSplitPath(draft);
        if (again === null && sendDraft !== draft) {
            edit(withSplitPath);
        }
        const blocked = again === null ? blockedBecause(sendDraft, pathValues, api.meta?.keys ?? null) : null;

        if (blocked !== null) {
            setProblem(blocked);

            return;
        }

        isInFlight.current = true;
        setIsSending(true);
        setProblem(null);
        const payload = {
            requestId: isNew ? null : selectedId,
            app: appName,
            method: sendDraft.method,
            path: again === null ? fillPath(sendDraft.path, pathValues) : sendDraft.path,
            parameters: sendDraft.parameters.filter((row) => row.name !== ''),
            headers: sendDraft.headers.filter((row) => row.name !== ''),
            body: sendDraft.body,
            keyLabel: sendDraft.keyLabel,
        };
        // The same send, tried again, keeps its key, so that the server makes it once.
        const signature = JSON.stringify(payload);
        const clientKey = sendKey.current?.signature === signature ? sendKey.current.key : crypto.randomUUID();
        sendKey.current = { signature, key: clientKey };

        try {
            const response = await api.send({ ...payload, clientKey });
            sendKey.current = null;
            sentHere.current.add(response.id);
            setSentCount((count) => count + 1);

            if (again === null) {
                setDrafts((current) => without(current, selectedId));
            }

            setChosenId(response.requestId);
            setChosenResponseId(response.id);
        } catch (failure) {
            setProblem(failure instanceof Error ? failure.message : 'Yak could not send the request.');
        } finally {
            isInFlight.current = false;
            setIsSending(false);
        }
    };

    const pasteCurl = (text: string): boolean => {
        const parsed = parseCurl(text);

        if (parsed === null) {
            return false;
        }

        edit((current) => ({ ...parsed.draft, keyLabel: parsed.draft.keyLabel ?? current.keyLabel }));
        setCurlHost(parsed.host);

        return true;
    };
    const makeNewKeys = () =>
        api
            .resetKey()
            .then(() => toast.success('The test keys were deleted. New ones are made when a request is sent.'))
            .catch((failure: unknown) => setProblem(failure instanceof Error ? failure.message : 'Yak could not delete the keys.'));
    // A finished response does not change, so its body is read once and kept by id.
    const loadBody = (responseId: string): Promise<ApiResponseBody> => {
        const kept = bodies.current.get(responseId);

        if (kept !== undefined) {
            return kept;
        }

        const reading = api.loadBody(responseId);
        bodies.current.set(responseId, reading);
        reading.catch(() => bodies.current.delete(responseId));

        return reading;
    };
    const removeSelected = async () => {
        await api.remove(selectedId);
        setDrafts((current) => without(current, selectedId));
        setChosenId(null);
        setChosenResponseId(null);
    };
    const curlKey = api.meta?.keys?.find((key) => key.label === baseDraft?.keyLabel) ?? null;
    const askYak = () => onAskYak?.(askYakToAddOpenApi);
    const cancel = (responseId: string) => void api.cancel(responseId).catch((failure: unknown) => toast.error(failure instanceof Error ? failure.message : 'Yak could not cancel the request.'));

    if (api.isLoading) {
        return (
            <div className="flex flex-1 items-center justify-center p-6 text-[13px] text-muted" data-testid="api-requests-view">
                Reading the requests
            </div>
        );
    }

    if (api.error !== null && api.meta === null) {
        return (
            <div className="flex flex-1 items-center justify-center p-6 text-[13px] text-muted" data-testid="api-requests-view">
                {api.error}
            </div>
        );
    }

    return (
        // A container query styles what is inside the container, so the layout that follows the panel's width sits one level down.
        <div className="@container flex min-h-0 min-w-0 flex-1" data-testid="api-requests-view">
            <div
                className="flex min-h-0 min-w-0 flex-1 @max-[44rem]:flex-col @max-[44rem]:[&_[role=tab]]:min-w-11 @max-[44rem]:[&_button]:min-h-11 @max-[44rem]:[&_button]:min-w-11 @max-[44rem]:[&_input:not([type=checkbox])]:min-h-11"
                onKeyDown={(event) => {
                    if ((event.metaKey || event.ctrlKey) && event.key === 'Enter') {
                        event.preventDefault();
                        void send();
                    }
                }}
            >
                <span className="sr-only" aria-live="polite" data-testid="api-response-announce">
                    <span key={announcement?.id}>{announcement?.text}</span>
                </span>
                <RequestList requests={requests} meId={meId} selectedId={selectedId} hasNewRequest={isNew || NEW_REQUEST in drafts} isChanged={isUnsent} onSelect={open} onNew={startNew} />
                {isOpenedRequestMissing ? (
                    <p className="flex-1 p-3 text-[12.5px] text-muted" data-testid="api-request-missing">
                        This request was deleted.
                    </p>
                ) : (
                <div className="flex min-h-0 min-w-0 flex-1 flex-col overflow-y-auto">
                    <ThreadNotice thread={thread} targetThreadId={targetThreadId} canDrive={canDrive} />
                    {hasLoadFailed && (
                        <p className="flex items-center gap-2 px-3 pt-3 text-[12.5px] text-muted" data-testid="api-request-load-failed">
                            The request could not be loaded.
                            <button type="button" onClick={() => setLoadAttempt((current) => current + 1)} className="cursor-pointer text-accent-text hover:underline">
                                Retry
                            </button>
                        </p>
                    )}
                    <RequestEditor
                        key={selectedId}
                        request={selected}
                        draft={draft}
                        isChanged={hasChanges}
                        isOwn={isOwn}
                        keys={api.meta?.keys ?? null}
                        host={host}
                        endpoints={api.endpoints}
                        pathValues={pathValues}
                        curlHost={curlHost}
                        problem={problem}
                        dataNotice={api.meta?.dataNotice ?? null}
                        isSending={isSending}
                        isClosed={!canSend}
                        isLoading={isBaseLoading}
                        shownStatus={shown?.status ?? null}
                        keyFailure={selected !== null && selected.responses[0] !== undefined && isKeyFailure(selected.responses[0]) ? (selected.responses[0].error ?? 'The test key could not be made.') : null}
                        canAskYak={canDrive && onAskYak !== undefined}
                        onEdit={edit}
                        onPathValues={setPathValues}
                        onDiscard={() => setDrafts((current) => without(current, selectedId))}
                        onSend={() => void send()}
                        onRename={(name) => selected !== null && void api.rename(selected.id, name).catch((failure: unknown) => setProblem(failure instanceof Error ? failure.message : 'Yak could not rename the request.'))}
                        onOpenSource={() => selected?.sourceRequestId != null && open(selected.sourceRequestId)}
                        onMakeNewKeys={() => void makeNewKeys()}
                        onAskYak={askYak}
                        onPasteCurl={pasteCurl}
                    />
                    {selected !== null && shown !== null ? (
                        <ResponseView
                            request={selected}
                            requests={requests}
                            response={shown}
                            context={{ threadFingerprint: api.meta?.threadFingerprint ?? null, isTurnRunning: api.meta?.isTurnRunning ?? false, isSandboxRemoved: thread.preview.state === 'destroyed' }}
                            isChanged={hasChanges}
                            curl={baseDraft !== null && api.meta?.port != null ? curlFor(baseDraft, api.meta.port, curlKey) : null}
                            loadBody={loadBody}
                            notes={canDrive ? notes : undefined}
                            onAskYak={canDrive ? onAskYak : undefined}
                            stateCard={
                                <SendingState
                                    thread={thread}
                                    targetThreadId={targetThreadId}
                                    canDrive={canDrive}
                                    response={shown}
                                    canSend={canSend}
                                    onCancel={() => cancel(shown.id)}
                                    onSendAgain={baseDraft === null ? null : () => void send(baseDraft)}
                                    onAskYak={canDrive ? onAskYak : undefined}
                                />
                            }
                            compareWithId={compareWithId}
                            onPick={(responseId) => {
                                setCompareWithId(null);
                                setChosenResponseId(responseId);
                            }}
                            onDelete={removeSelected}
                        />
                    ) : (
                        <div className="flex flex-1 flex-col items-center justify-center gap-2.5 bg-panel-2/40 p-6 text-[13px] text-muted" data-testid="api-no-response">
                            <span className="grid size-9 place-items-center rounded-card bg-panel-2" aria-hidden="true">
                                <Braces size={17} />
                            </span>
                            No response yet
                        </div>
                    )}
                </div>
                )}
            </div>
        </div>
    );
}
