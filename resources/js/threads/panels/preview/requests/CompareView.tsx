import { unifiedMergeView } from '@codemirror/merge';
import { Compartment, EditorState } from '@codemirror/state';
import { EditorView, lineNumbers } from '@codemirror/view';
import { useEffect, useRef } from 'react';
import { bladeTheme } from '@/components/editor/bladeTheme';
import { detectLanguage } from '@/components/editor/languageForFile';
import { themeHighlighting } from '@/components/editor/themeHighlighting';
import { changedHeaders, comparableBody } from '@/threads/api-requests/compareResponses';
import { responseExtension } from '@/threads/api-requests/responseFile';
import type { ApiResponseBody, ApiResponseItem } from '@/types/api-requests';

type Props = {
    /** Names the language of the body for highlighting. */
    fileName: string;
    shown: ApiResponseItem;
    shownBody: ApiResponseBody | null;
    other: ApiResponseItem;
    otherBody: ApiResponseBody | null;
    /** True when either body could not be read. */
    hasFailed: boolean;
    onRetry: () => void;
    /** The other answered responses of this request, and the one that is compared with now. */
    choices: ApiResponseItem[];
    onChoose: (responseId: string) => void;
};

/** Read-only diff in one column: the lines of `after` with what changed from `before` marked, and unchanged stretches folded. */
function BodyDiff({ before, after, label, fileName }: { before: string; after: string; label: string; fileName: string }) {
    const host = useRef<HTMLDivElement>(null);

    useEffect(() => {
        const language = new Compartment();
        const view = new EditorView({
            parent: host.current!,
            state: EditorState.create({
                doc: after,
                extensions: [
                    EditorState.readOnly.of(true),
                    lineNumbers(),
                    EditorView.lineWrapping,
                    bladeTheme,
                    themeHighlighting,
                    language.of([]),
                    unifiedMergeView({ original: before, mergeControls: false, gutter: true, collapseUnchanged: { margin: 3, minSize: 6 } }),
                    EditorView.contentAttributes.of({ 'aria-label': label }),
                ],
            }),
        });

        let cancelled = false;
        detectLanguage(fileName)
            ?.load()
            .then((loaded) => !cancelled && view.dispatch({ effects: language.reconfigure(loaded) }))
            // An unloadable mode leaves the diff readable as plain text.
            .catch(() => undefined);

        return () => {
            cancelled = true;
            view.destroy();
        };
    }, [before, after, label, fileName]);

    return <div ref={host} className="h-full min-h-0 [&_.cm-editor]:h-full" />;
}

const summary = (response: ApiResponseItem) => `${response.status ?? 'No answer'}${response.durationMs === null ? '' : ` · ${response.durationMs} ms`}`;
const describe = (response: ApiResponseItem) => `${summary(response)} · ${new Date(response.createdAt).toLocaleString()}`;

/** The shown response next to another one: the headers that differ above, then the body in one column with only the changed lines open. */
export function CompareView({ fileName, shown, shownBody, other, otherBody, hasFailed, onRetry, choices, onChoose }: Props) {
    const isReady = shownBody !== null && otherBody !== null;
    const changes = isReady ? changedHeaders(otherBody.headers, shownBody.headers) : [];

    return (
        <div className="flex min-h-0 flex-1 flex-col gap-2" data-testid="api-compare">
            <div className="flex flex-wrap items-center gap-2 text-[12.5px]">
                <p className="font-mono text-body" data-testid="api-compare-title">
                    Before {summary(other)}, now {summary(shown)}
                </p>
                <label className="ml-auto flex items-center gap-1.5 text-muted">
                    Compare with
                    <select value={other.id} onChange={(event) => onChoose(event.target.value)} className="rounded-control border border-hair bg-app px-1.5 py-0.5 text-[12px] text-body">
                        {choices.map((choice) => (
                            <option key={choice.id} value={choice.id}>
                                {describe(choice)}
                            </option>
                        ))}
                    </select>
                </label>
            </div>
            {!isReady && (
                <p className="flex items-center gap-2 text-[12.5px] text-muted" data-testid="api-compare-status">
                    {hasFailed ? (
                        <>
                            The responses could not be loaded.
                            <button type="button" onClick={onRetry} className="cursor-pointer text-accent-text hover:underline">
                                Retry
                            </button>
                        </>
                    ) : (
                        'Reading…'
                    )}
                </p>
            )}
            {isReady && (
                <>
                    <ul className="flex flex-col gap-0.5 text-[12.5px]" aria-label="Headers that differ" data-testid="api-compare-headers">
                        {changes.length === 0 && <li className="text-muted">No headers changed.</li>}
                        {changes.map((header) => (
                            <li key={header.name} className="font-mono">
                                <span className="text-body">{header.name}</span>{' '}
                                <span className="text-muted">{header.before === null ? `added: ${header.after}` : header.after === null ? `missing, was ${header.before}` : `${header.before} to ${header.after}`}</span>
                            </li>
                        ))}
                    </ul>
                    {shownBody.body === null || otherBody.body === null ? (
                        <p className="text-[12.5px] text-muted">One of the responses has no text to compare.</p>
                    ) : (
                        <div className="h-80 min-h-0 overflow-hidden rounded-chip border border-hair" data-testid="api-compare-body">
                            <BodyDiff before={comparableBody(otherBody.body, otherBody.contentType)} after={comparableBody(shownBody.body, shownBody.contentType)} label={`Differences in the body, ${responseExtension(shownBody.contentType)}`} fileName={fileName} />
                        </div>
                    )}
                </>
            )}
        </div>
    );
}
