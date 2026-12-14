import { defaultKeymap, history, historyKeymap, indentWithTab } from '@codemirror/commands';
import { completionKeymap } from '@codemirror/autocomplete';
import { EditorState, type Extension } from '@codemirror/state';
import { EditorView, highlightActiveLine, keymap, lineNumbers } from '@codemirror/view';
import { useEffect, useRef } from 'react';
import { bladeOverlay, bladeTheme, variableAutocomplete } from './bladeTheme';

export function CodeEditor({
    value,
    onChange,
    variables = [],
    onSave,
    ariaLabel = 'Prompt editor',
    'data-testid': dataTestId,
    languageExtensions,
    wrapLines = true,
    onReady,
}: {
    value: string;
    onChange: (value: string) => void;
    /** Only used by the default Blade highlighting -- ignored when `languageExtensions` is passed. */
    variables?: string[];
    onSave?: () => void;
    ariaLabel?: string;
    'data-testid'?: string;
    /**
     * Syntax highlighting / autocomplete extensions for the field's language.
     * Defaults to Blade `{{ $var }}` / `@directive` highlighting plus
     * `$variable` autocomplete, which is what the Prompts page relies on.
     * Pass an empty array for freeform prose with no highlighting.
     */
    languageExtensions?: Extension[];
    /** Wraps long lines instead of letting them widen the editor and the page. On by default; pass `false` to opt out. */
    wrapLines?: boolean;
    /** Called with the editor view once it exists, and with null when it is torn down. */
    onReady?: (view: EditorView | null) => void;
}) {
    const host = useRef<HTMLDivElement>(null);
    const viewRef = useRef<EditorView | null>(null);
    const variablesRef = useRef(variables);
    const onChangeRef = useRef(onChange);
    const onSaveRef = useRef(onSave);
    const onReadyRef = useRef(onReady);

    variablesRef.current = variables;
    onChangeRef.current = onChange;
    onSaveRef.current = onSave;
    onReadyRef.current = onReady;

    useEffect(() => {
        const el = host.current!;

        const updateListener = EditorView.updateListener.of((update) => {
            if (update.docChanged) {
                onChangeRef.current(update.state.doc.toString());
            }
        });

        const saveKeymap = keymap.of([
            {
                key: 'Mod-s',
                run: () => {
                    onSaveRef.current?.();
                    return true;
                },
            },
        ]);

        const state = EditorState.create({
            doc: value,
            extensions: [
                history(),
                lineNumbers(),
                highlightActiveLine(),
                saveKeymap,
                keymap.of([...defaultKeymap, ...historyKeymap, ...completionKeymap, indentWithTab]),
                ...(languageExtensions ?? [bladeOverlay(), variableAutocomplete(variablesRef)]),
                bladeTheme,
                ...(wrapLines ? [EditorView.lineWrapping] : []),
                EditorView.contentAttributes.of({ 'aria-label': ariaLabel, tabindex: '0' }),
                updateListener,
            ],
        });

        const view = new EditorView({ state, parent: el });
        viewRef.current = view;
        onReadyRef.current?.(view);

        return () => {
            onReadyRef.current?.(null);
            view.destroy();
            viewRef.current = null;
        };
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    useEffect(() => {
        const view = viewRef.current;
        if (view && value !== view.state.doc.toString()) {
            view.dispatch({ changes: { from: 0, to: view.state.doc.length, insert: value } });
        }
    }, [value]);

    return <div ref={host} className="h-full min-h-0 [&_.cm-editor]:h-full" data-testid={dataTestId} />;
}
