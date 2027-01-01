import { ConfirmDialog, Menu, cn, toast } from '@geocodio/console-ui';
import { ChevronDown, GitCompareArrows, MessageSquare } from 'lucide-react';
import { useEffect, useMemo, useState, type ReactNode } from 'react';
import { Fold } from '@/components/Fold';
import { THREAD_GROUP } from '@/commandPalette/threadPageActions';
import type { PaletteAction } from '@/commandPalette/types';
import { useCommandPaletteActions } from '@/commandPalette/useCommandPaletteActions';
import { CodeViewer } from '@/components/editor/CodeViewer';
import { baselineFor, comparableBody, readableBody } from '@/threads/api-requests/compareResponses';
import { isTextType, responseExtension } from '@/threads/api-requests/responseFile';
import { askWhyMessage, keyWords, sizeWords, stateLabel, stateWords, statusWords, type ResponseContext } from '@/threads/api-requests/responseWords';
import type { ThreadNotesHandle } from '@/threads/notes/useThreadNotes';
import type { ApiRequestItem, ApiResponseBody, ApiResponseItem } from '@/types/api-requests';
import { CompareView } from './CompareView';
import { ResponseNote } from './ResponseNote';
import { ResponseMenu } from './ResponseMenu';
import { statusBackground, statusTone } from './methodTone';

type Props = {
    request: ApiRequestItem;
    /** Every request of the thread, to find the original of a changed copy. */
    requests: ApiRequestItem[];
    response: ApiResponseItem;
    context: ResponseContext;
    isChanged: boolean;
    /** The command for the shown response, or null while the request it was sent with is not known. */
    curl: string | null;
    loadBody: (responseId: string) => Promise<ApiResponseBody>;
    /** The thread's notes; without them, or for a person who cannot drive the thread, there is no Add note. */
    notes?: ThreadNotesHandle;
    /** The card for a response that has no answer yet or failed; shown in place of the body. */
    stateCard?: ReactNode;
    /** Puts a message into the composer; absent for a person who cannot drive the thread. */
    onAskYak?: (message: string) => void;
    /** Shows Compare with this response as soon as the response is shown, as a card in the conversation asks. */
    compareWithId?: string | null;
    onPick: (responseId: string) => void;
    onDelete: () => Promise<void>;
};

type Part = 'body' | 'headers';
const parts: { id: Part; label: string }[] = [
    { id: 'body', label: 'Body' },
    { id: 'headers', label: 'Headers' },
];

/** The body and headers of one response, read when it is shown; `retry` reads them again after a failure. */
function useBody(loadBody: Props['loadBody'], responseId: string | null): { body: ApiResponseBody | null; hasFailed: boolean; retry: () => void } {
    const [loaded, setLoaded] = useState<ApiResponseBody | null>(null);
    const [failedId, setFailedId] = useState<string | null>(null);
    const [attempt, setAttempt] = useState(0);

    useEffect(() => {
        if (responseId === null) {
            return;
        }

        let isCurrent = true;
        setFailedId(null);
        loadBody(responseId)
            .then((body) => isCurrent && setLoaded(body))
            .catch(() => isCurrent && setFailedId(responseId));

        return () => {
            isCurrent = false;
        };
        // A body is read again only for another response or a retry.
    // oxlint-disable-next-line react-hooks/exhaustive-deps -- loadBody is a prop that may be new every render
    }, [responseId, attempt]);

    return { body: loaded !== null && loaded.id === responseId ? loaded : null, hasFailed: failedId !== null && failedId === responseId, retry: () => setAttempt((current) => current + 1) };
}

const hasAnswered = (response: ApiResponseItem) => response.state === 'answered';

/** The shown response: status, a menu of earlier sends, the body and headers, Compare and the actions menu. */
function senderName(response: ApiResponseItem): string {
    return response.sentBy === 'yak' ? 'Yak' : (response.sentByUser?.name ?? 'You');
}

function timeWords(response: ApiResponseItem): string {
    return new Date(response.createdAt).toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' });
}

export function ResponseView({ request, requests, response, context, isChanged, curl, loadBody, notes, stateCard, onAskYak, compareWithId = null, onPick, onDelete }: Props) {
    const [part, setPart] = useState<Part>('body');
    const [isComparing, setIsComparing] = useState(compareWithId !== null);
    const [compareId, setCompareId] = useState<string | null>(compareWithId);
    const [isNoting, setIsNoting] = useState(false);
    const [isConfirmingDelete, setIsConfirmingDelete] = useState(false);
    const [isDeleting, setIsDeleting] = useState(false);

    // A failed send has a body only when part of an answer came back.
    const isFinished = response.state === 'answered' || (response.state === 'failed' && response.hasBody);
    const hasStateCard = ['waiting', 'queued', 'sending', 'failed'].includes(response.state);
    const { body, hasFailed, retry } = useBody(loadBody, isFinished ? response.id : null);

    const baseline = hasAnswered(response) ? baselineFor(request, response, requests) : null;
    const choices = [...request.responses.filter((candidate) => hasAnswered(candidate) && candidate.id !== response.id), ...(baseline !== null && !request.responses.some((candidate) => candidate.id === baseline.id) ? [baseline] : [])];
    const other = choices.find((candidate) => candidate.id === compareId) ?? baseline;
    const canCompare = other !== null && !isChanged;
    const { body: otherBody, hasFailed: hasOtherFailed, retry: retryOther } = useBody(loadBody, isComparing && canCompare ? other.id : null);

    // The response before this one, when the code changed between them: the body is read to tell whether the answer did too.
    const before = request.responses.slice(request.responses.findIndex((candidate) => candidate.id === response.id) + 1).find(hasAnswered) ?? null;
    const isAfterCodeChange = hasAnswered(response) && !response.isBodyCut && before !== null && !before.isBodyCut && response.codeFingerprint !== null && before.codeFingerprint !== null && response.codeFingerprint !== before.codeFingerprint;
    const { body: beforeBody } = useBody(loadBody, isAfterCodeChange ? before.id : null);
    const readableText = useMemo(() => readableBody(body?.body ?? '', body?.contentType ?? null), [body]);
    const isSameAsBefore = isAfterCodeChange && body !== null && beforeBody !== null && body.body !== null && before.status === response.status && comparableBody(body.body, body.contentType) === comparableBody(beforeBody.body ?? '', beforeBody.contentType);

    useEffect(() => {
        setIsComparing(compareWithId !== null);
        setCompareId(compareWithId);
        setIsNoting(false);
    }, [response.id, compareWithId]);

    const canNote = notes !== undefined && hasAnswered(response);

    // N is the palette's Add note shortcut, which stays quiet while a person types or a menu or dialog is open.
    const noteActions = useMemo<PaletteAction[]>(
        () => (canNote ? [{ id: 'response-add-note', label: 'Add note', keywords: ['note', 'comment', 'response'], shortcut: 'addNote', run: () => setIsNoting(true) }] : []),
        [canNote],
    );
    useCommandPaletteActions(THREAD_GROUP, noteActions);

    const words = stateWords(response, { ...context, isSameAsBefore });
    const isText = isTextType(response.contentType);
    const isFaded = isChanged || words.isStale;
    const extension = responseExtension(response.contentType);
    const hasText = body !== null && body.body !== null;

    const copy = (text: string, message: string) =>
        (navigator.clipboard?.writeText(text) ?? Promise.reject(new Error('No clipboard'))).then(
            () => toast.success(message),
            () => toast.error('Could not copy.'),
        );
    const download = () => {
        const link = document.createElement('a');
        const address = URL.createObjectURL(new Blob([body?.body ?? ''], { type: response.contentType ?? 'text/plain' }));
        link.href = address;
        link.download = `response.${extension}`;
        link.click();
        setTimeout(() => URL.revokeObjectURL(address), 1000);
    };

    return (
        <div className="flex min-h-0 flex-1 flex-col gap-2 p-3" data-testid="api-response">
            <div className="flex flex-wrap items-center gap-2 text-[12.5px]">
                <span
                    className={cn('inline-flex h-[22px] items-center gap-1.5 rounded-pill px-2 font-mono text-[12px] font-semibold', response.state === 'answered' && response.status !== null ? `${statusTone(response.status)} ${statusBackground(response.status)}` : 'bg-panel-2 text-body')}
                    data-testid="api-response-status"
                >
                    {response.state === 'answered' && response.status !== null && <span className="size-1.5 rounded-pill bg-current" aria-hidden="true" />}
                    {response.state === 'answered' ? statusWords(response.status ?? 0) : stateLabel(response)}
                </span>
                {response.state === 'answered' && (
                    <span className="font-mono text-[12px] text-muted">
                        {response.durationMs !== null && `${response.durationMs} ms`}
                        {response.durationMs !== null && <span className="mx-2 inline-block size-[3px] rounded-pill bg-faint align-middle" aria-hidden="true" />}
                        {sizeWords(response.bodyBytes)}
                    </span>
                )}
                <span className="ml-auto flex items-center gap-1.5">
                    <Menu
                        aria-label="Response shown"
                        disabled={isChanged}
                        className="inline-flex cursor-pointer items-center gap-1.5 rounded-control px-2 py-1 text-[12px] text-muted hover:bg-panel-2 hover:text-body disabled:cursor-not-allowed disabled:opacity-50"
                        trigger={
                            <>
                                {senderName(response)}, {timeWords(response)}
                                <ChevronDown size={12} aria-hidden="true" />
                            </>
                        }
                        items={request.responses.map((candidate) => ({
                            key: candidate.id,
                            label: `${senderName(candidate)} · ${candidate.status ?? stateLabel(candidate)} · ${timeWords(candidate)}`,
                            checked: candidate.id === response.id,
                            testId: `api-response-option-${candidate.id}`,
                            onSelect: () => onPick(candidate.id),
                        }))}
                    />
                    {canNote && (
                        <button type="button" aria-pressed={isNoting} onClick={() => setIsNoting((current) => !current)} className={cn('inline-flex cursor-pointer items-center gap-1.5 rounded-control px-2 py-1 text-[12.5px] font-medium text-muted hover:bg-panel-2 hover:text-body', isNoting && 'bg-panel-2 text-body')} data-testid="api-response-add-note">
                            <MessageSquare size={13} aria-hidden="true" />
                            Add note
                        </button>
                    )}
                    {canCompare && (
                        <button
                            type="button"
                            aria-pressed={isComparing}
                            onClick={() => setIsComparing((current) => !current)}
                            className={cn('inline-flex cursor-pointer items-center gap-1.5 rounded-control px-2 py-1 text-[12.5px] font-medium text-muted hover:bg-panel-2 hover:text-body', isComparing && 'bg-panel-2 text-body')}
                        >
                            <GitCompareArrows size={13} aria-hidden="true" />
                            Compare
                        </button>
                    )}
                    <ResponseMenu
                        isBodyReady={hasText}
                        canCopyAsCurl={curl !== null}
                        canDelete
                        onCopy={() => void copy(body?.body ?? '', 'Copied the response.')}
                        onDownload={download}
                        onCopyAsCurl={() => curl !== null && void copy(curl, "Copied. Run it in this thread's Terminal.")}
                        onDelete={() => setIsConfirmingDelete(true)}
                    />
                </span>
            </div>
            {isChanged && (
                <p role="status" className="text-[12.5px] text-muted">
                    This response is from before your changes. Send the request to update it.
                </p>
            )}
            <Fold isOpen={isNoting && canNote}>
                {isNoting && canNote && <ResponseNote response={response} notes={notes} onClose={() => setIsNoting(false)} />}
            </Fold>
            {hasStateCard ? stateCard : words.text !== '' && <p className="text-[12.5px] text-muted">{words.text}</p>}
            {!hasStateCard && words.cutText !== '' && (
                <p className="text-[12.5px] text-muted" data-testid="api-response-cut">
                    {words.cutText}
                </p>
            )}
            {keyWords(response) !== null && (
                <p className="text-[12.5px] text-muted" data-testid="api-key-used">
                    {keyWords(response)}
                </p>
            )}
            {response.state === 'answered' && (response.status ?? 0) >= 500 && onAskYak !== undefined && (
                <div>
                    <button type="button" onClick={() => onAskYak(askWhyMessage(response))} className="cursor-pointer rounded-control border border-hair px-2.5 py-0.5 text-[12px] text-body">
                        Ask Yak why
                    </button>
                </div>
            )}

            {isComparing && canCompare ? (
                <CompareView fileName={`response.${extension === 'html' ? 'txt' : extension}`} shown={response} shownBody={body} other={other} otherBody={otherBody} hasFailed={hasFailed || hasOtherFailed} onRetry={() => { retry(); retryOther(); }} choices={choices} onChoose={setCompareId} />
            ) : (
                isFinished && (
                    <>
                        <div
                            role="tablist"
                            aria-label="Response parts"
                            className="flex gap-1 border-b border-hair"
                            onKeyDown={(event) => {
                                const step = event.key === 'ArrowRight' ? 1 : event.key === 'ArrowLeft' ? -1 : 0;

                                if (step !== 0) {
                                    event.preventDefault();
                                    const next = parts[(parts.findIndex((candidate) => candidate.id === part) + step + parts.length) % parts.length].id;
                                    setPart(next);
                                    document.getElementById(`api-response-tab-${next}`)?.focus();
                                }
                            }}
                        >
                            {parts.map(({ id, label }) => (
                                <button
                                    key={id}
                                    id={`api-response-tab-${id}`}
                                    type="button"
                                    role="tab"
                                    aria-selected={part === id}
                                    aria-controls="api-response-tabpanel"
                                    tabIndex={part === id ? 0 : -1}
                                    onClick={() => setPart(id)}
                                    className={cn('-mb-px cursor-pointer border-b-2 px-2 py-1.5 text-[12.5px]', part === id ? 'border-accent text-body' : 'border-transparent text-muted hover:text-body')}
                                >
                                    {label}
                                </button>
                            ))}
                        </div>
                        <div role="tabpanel" id="api-response-tabpanel" aria-labelledby={`api-response-tab-${part}`} className="min-h-0">
                            {hasFailed ? (
                                <p className="flex items-center gap-2 text-[12.5px] text-muted" data-testid="api-response-load-failed">
                                    The response could not be loaded.
                                    <button type="button" onClick={retry} className="cursor-pointer text-accent-text hover:underline">
                                        Retry
                                    </button>
                                </p>
                            ) : part === 'headers' ? (
                                <dl className={cn('flex flex-col gap-0.5 font-mono text-[12px]', isFaded && 'opacity-50')} data-testid="api-response-headers">
                                    {(body?.headers ?? []).map((header, index) => (
                                        <div key={`${header.name}${index}`} className="flex gap-2">
                                            <dt className="shrink-0 text-body">{header.name}</dt>
                                            <dd className="min-w-0 break-words text-muted">{header.value}</dd>
                                        </div>
                                    ))}
                                </dl>
                            ) : !isText ? (
                                <p className={cn('text-[12.5px] text-muted', isFaded && 'opacity-50')} data-testid="api-response-not-text">
                                    {response.contentType}, {sizeWords(response.bodyBytes)}. This is not text, so it is not shown.
                                </p>
                            ) : (
                                response.hasBody && (
                                    <div className={cn('h-80 overflow-hidden rounded-chip border border-hair bg-app', isFaded && 'opacity-50')} data-testid="api-response-body">
                                        <CodeViewer value={readableText} fileName={`response.${extension === 'html' ? 'txt' : extension}`} hasFolding hasSearch />
                                    </div>
                                )
                            )}
                        </div>
                    </>
                )
            )}

            <ConfirmDialog
                open={isConfirmingDelete}
                onOpenChange={setIsConfirmingDelete}
                title="Delete this request?"
                body={`${request.name} and its ${request.responses.length === 1 ? 'response are' : `${request.responses.length} responses are`} removed for everyone in this thread.`}
                confirmLabel="Delete request"
                busy={isDeleting}
                onConfirm={() => {
                    setIsDeleting(true);
                    onDelete()
                        .then(() => setIsConfirmingDelete(false))
                        .catch((failure: unknown) => toast.error(failure instanceof Error ? failure.message : 'Yak could not delete the request.'))
                        .finally(() => setIsDeleting(false));
                }}
            />
        </div>
    );
}
