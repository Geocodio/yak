import { json } from '@codemirror/lang-json';
import { Prec, type Extension } from '@codemirror/state';
import { keymap } from '@codemirror/view';
import { Select } from '@geocodio/console-ui';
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
                    <Select
                        aria-label="Type"
                        className="h-7 w-24"
                        options={[
                            { value: 'json', label: 'JSON' },
                            { value: 'csv', label: 'CSV' },
                            { value: 'text', label: 'Text' },
                        ]}
                        value={type}
                        onChange={(next) => next !== null && onType(next as BodyType)}
                    />
                </label>
                {examples.length > 0 && (
                    <label className="flex items-center gap-2">
                        Example
                        <Select
                            aria-label="Example"
                            className="h-7"
                            options={examples.map((example) => ({ value: example.name, label: example.name }))}
                            value={chosen?.name ?? examples[0].name}
                            onChange={(next) => next !== null && onBody(examples.find((example) => example.name === next)?.value ?? body)}
                        />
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
