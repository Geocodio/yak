import { json } from '@codemirror/lang-json';
import { Prec, type Extension } from '@codemirror/state';
import { keymap } from '@codemirror/view';
import { useMemo } from 'react';
import { CodeEditor } from '@/components/editor/CodeEditor';
import type { ApiEndpoint, ApiRow } from '@/types/api-requests';

type BodyType = 'json' | 'csv' | 'text';

const contentTypes: Record<BodyType, string> = { json: 'application/json', csv: 'text/csv', text: 'text/plain' };

export function bodyTypeOf(headers: ApiRow[]): BodyType {
    const value = headers.find((row) => row.isOn && row.name.toLowerCase() === 'content-type')?.value ?? contentTypes.json;

    return /csv/i.test(value) ? 'csv' : /json/i.test(value) ? 'json' : 'text';
}

/** The headers with the Content-Type of a body type. Without one the app would read the body as a form. */
export function withBodyType(headers: ApiRow[], type: BodyType): ApiRow[] {
    const at = headers.findIndex((row) => row.name.toLowerCase() === 'content-type');
    const row: ApiRow = { name: 'Content-Type', value: contentTypes[type], isOn: true };

    return at === -1 ? [...headers, row] : headers.map((candidate, index) => (index === at ? row : candidate));
}

type Props = {
    body: string;
    headers: ApiRow[];
    endpoint: ApiEndpoint | null;
    onBody: (body: string) => void;
    onType: (type: BodyType) => void;
};

function isValidJson(text: string): boolean {
    try {
        JSON.parse(text);

        return true;
    } catch {
        return false;
    }
}

export function BodyEditor({ body, headers, endpoint, onBody, onType }: Props) {
    const type = bodyTypeOf(headers);
    const examples = endpoint?.bodyExamples ?? [];
    const chosen = examples.find((example) => example.value === body);
    // Cmd or Ctrl+Enter sends the request: the editor must not take it as a new line. The key reaches the view's own handler.
    const extensions = useMemo<Extension[]>(() => [Prec.highest(keymap.of([{ key: 'Mod-Enter', run: () => true }])), ...(type === 'json' ? [json()] : [])], [type]);

    if (endpoint?.isUploadOnly === true) {
        return (
            <p className="p-3 text-[12.5px] text-muted" data-testid="api-upload-only">
                This endpoint only takes a file upload, and a file cannot be chosen here yet.
            </p>
        );
    }

    return (
        <div className="flex flex-col gap-2 p-3">
            <div className="flex flex-wrap items-center gap-2 text-[12.5px] text-muted">
                <label className="flex items-center gap-2">
                    Type
                    <select aria-label="Type" value={type} onChange={(event) => onType(event.target.value as BodyType)} className="rounded-control border border-hair bg-app px-2 py-1 text-body">
                        <option value="json">JSON</option>
                        <option value="csv">CSV</option>
                        <option value="text">Text</option>
                    </select>
                </label>
                {examples.length > 0 && (
                    <label className="flex items-center gap-2">
                        Example
                        <select aria-label="Example" value={chosen?.name ?? examples[0].name} onChange={(event) => onBody(examples.find((example) => example.name === event.target.value)?.value ?? body)} className="rounded-control border border-hair bg-app px-2 py-1 text-body">
                            {examples.map((example) => (
                                <option key={example.name} value={example.name}>
                                    {example.name}
                                </option>
                            ))}
                        </select>
                    </label>
                )}
                {type === 'json' && (
                    <button
                        type="button"
                        onClick={() => isValidJson(body) && onBody(JSON.stringify(JSON.parse(body), null, 2))}
                        disabled={body === '' || !isValidJson(body)}
                        className="cursor-pointer text-accent-text hover:underline disabled:cursor-default disabled:text-faint disabled:no-underline"
                    >
                        Format
                    </button>
                )}
            </div>
            <div className="h-52 overflow-hidden rounded-control border border-hair">
                <CodeEditor key={type} value={body} onChange={onBody} ariaLabel="Body" data-testid="api-body" languageExtensions={extensions} />
            </div>
            {chosen?.isCut === true && <p className="text-[12px] text-muted">This example was too large and is cut.</p>}
            {type === 'json' && body !== '' && !isValidJson(body) && <p className="text-[12px] text-warn">This is not valid JSON. You can still send it.</p>}
        </div>
    );
}
