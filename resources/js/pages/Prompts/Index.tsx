import { Head, router, useForm } from '@inertiajs/react';
import { Badge, Button, ConfirmDialog, PageHeader, cn, toast } from '@geocodio/console-ui';
import { AlertTriangle, Clock, GitCompare, Save } from 'lucide-react';
import { useEffect, useMemo, useRef, useState, type ReactNode } from 'react';
import { AppLayout } from '@/layouts/AppLayout';
import { settingsCrumbs } from '@/layouts/SettingsLayout';
import { CodeEditor } from '@/components/editor/CodeEditor';
import { DiffEditor } from '@/components/editor/DiffEditor';
import { HistoryDialog } from '@/components/prompts/HistoryDialog';
import { PreviewPane } from '@/components/prompts/PreviewPane';
import { PromptSidebar } from '@/components/prompts/PromptSidebar';
import prompts from '@/routes/prompts';
import type { PageProps } from '@/types/shared';
import type { PromptDetail, PromptFixtureOption, PromptGroup, PromptPreview, PromptVersionRow } from '@/types/prompts';

type Props = PageProps<{
    prompts: PromptGroup[];
    prompt: PromptDetail;
    fixtures: PromptFixtureOption[];
    fixtureIndex: number;
    preview: PromptPreview;
    versions: PromptVersionRow[];
    /** The "Tune PR reviews" suggestion this editor was opened from, with the prompt as it reads after the change. */
    suggestion: { id: number; title: string; why: string; content: string | null } | null;
}>;

function readCsrfCookie(): string {
    const match = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);
    return match ? decodeURIComponent(match[1]) : '';
}

/** Mirrors `PromptController::unusedVariables()`/`unknownVariables()` so the warning row updates on every keystroke, not just on page load. */
function computeVariableWarnings(content: string, variables: string[]): { unused: string[]; unknown: string[] } {
    const unused = variables.filter((v) => !new RegExp(`\\$${v}\\b`).test(content));

    const found = new Set<string>();
    const echoPattern = /\{\{\s*\$([A-Za-z_][A-Za-z0-9_]*)\b|\{!!\s*\$([A-Za-z_][A-Za-z0-9_]*)\b/g;
    let m: RegExpExecArray | null;
    while ((m = echoPattern.exec(content)) !== null) {
        found.add(m[1] ?? m[2]);
    }
    const unknown = Array.from(found).filter((v) => !variables.includes(v));

    return { unused, unknown };
}

export default function Index({ prompts: groups, prompt, fixtures, fixtureIndex: initialFixtureIndex, preview: initialPreview, versions, suggestion }: Props) {
    const [content, setContent] = useState(suggestion?.content ?? prompt.content);
    const [fixtureIndex, setFixtureIndex] = useState(initialFixtureIndex);
    const [preview, setPreview] = useState<PromptPreview>(initialPreview);
    const [showDiff, setShowDiff] = useState(false);
    const [pane, setPane] = useState<'edit' | 'preview'>('edit');
    const [showHistory, setShowHistory] = useState(false);
    const [showReset, setShowReset] = useState(false);
    const [resetBusy, setResetBusy] = useState(false);
    const [previewLoading, setPreviewLoading] = useState(false);

    useEffect(() => {
        setContent(suggestion?.content ?? prompt.content);
        setFixtureIndex(initialFixtureIndex);
        setPreview(initialPreview);
        setShowDiff(false);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [prompt.slug]);

    const form = useForm({ content: prompt.content });

    const save = () => {
        form.transform(() => ({ content, suggestion: suggestion?.id }));
        form.put(prompts.update.url(prompt.slug), { preserveScroll: true });
    };

    const debounceRef = useRef<ReturnType<typeof setTimeout> | null>(null);
    // Guards against a slow, stale preview response landing after a newer
    // one -- only the response for the most recently issued request is
    // ever applied.
    const previewGenerationRef = useRef(0);
    const previewAbortRef = useRef<AbortController | null>(null);

    useEffect(() => {
        if (debounceRef.current) {
            clearTimeout(debounceRef.current);
        }
        debounceRef.current = setTimeout(() => {
            const generation = ++previewGenerationRef.current;

            previewAbortRef.current?.abort();
            const controller = new AbortController();
            previewAbortRef.current = controller;

            setPreviewLoading(true);

            fetch(prompts.preview.url(prompt.slug), {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-XSRF-TOKEN': readCsrfCookie(),
                },
                body: JSON.stringify({ content, fixture: fixtureIndex }),
                signal: controller.signal,
            })
                .then((response) => {
                    if (!response.ok) {
                        throw new Error(`Preview request failed (${response.status}).`);
                    }

                    return response.json();
                })
                .then((data: PromptPreview) => {
                    if (generation === previewGenerationRef.current) {
                        setPreview(data);
                        setPreviewLoading(false);
                    }
                })
                .catch((error: unknown) => {
                    // Every keystroke aborts the previous request; that is
                    // expected and must not be reported as a failure.
                    if (error instanceof DOMException && error.name === 'AbortError') {
                        return;
                    }

                    if (generation !== previewGenerationRef.current) {
                        return;
                    }

                    // Showing stale output with no warning is worse than
                    // saying the preview could not be refreshed.
                    setPreview({
                        ok: false,
                        error: 'Could not refresh the preview. Check your connection and keep editing -- it retries on the next change.',
                    });
                    setPreviewLoading(false);
                });
        }, 400);

        return () => {
            if (debounceRef.current) {
                clearTimeout(debounceRef.current);
            }
            previewAbortRef.current?.abort();
        };
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [content, fixtureIndex, prompt.slug]);

    const warnings = useMemo(() => computeVariableWarnings(content, prompt.variables), [content, prompt.variables]);

    const loadVersion = (version: PromptVersionRow) => {
        fetch(prompts.versions.show.url([prompt.slug, version.id]), { headers: { Accept: 'application/json' } })
            .then((response) => {
                if (!response.ok) {
                    throw new Error(`Request failed (${response.status}).`);
                }

                return response.json();
            })
            .then((data: { content: string }) => {
                setContent(data.content);
                setShowHistory(false);
                toast.info(`Loaded version ${version.number} (unsaved).`);
            })
            .catch(() => {
                // Without this the click is a no-op and the dialog just sits there.
                toast.error(`Could not load version ${version.number}.`);
            });
    };

    const resetToDefault = () => {
        setResetBusy(true);
        router.delete(prompts.reset.url(prompt.slug), {
            preserveScroll: true,
            onFinish: () => {
                setResetBusy(false);
                setShowReset(false);
            },
        });
    };

    return (
        <>
            <Head title={`${prompt.label} · Prompts`} />
            <PageHeader
                crumbs={settingsCrumbs('prompts', prompt.label)}
                actions={
                    <Button variant="primary" icon={<Save size={13} />} pending={form.processing} onClick={save} data-testid="save-button">
                        Save <span className="ml-1.5 text-[10px] opacity-70">⌘S</span>
                    </Button>
                }
                overflow={[
                    { key: 'history', label: 'History', icon: <Clock size={13} />, onSelect: () => setShowHistory(true) },
                    {
                        key: 'diff',
                        label: showDiff ? 'Hide diff' : 'Diff',
                        icon: <GitCompare size={13} />,
                        onSelect: () => {
                            setShowDiff((value) => !value);
                            setPane('edit');
                        },
                        testId: 'toggle-diff',
                    },
                    ...(prompt.customized
                        ? [{ key: 'reset', label: 'Reset', danger: true, dividerAbove: true, onSelect: () => setShowReset(true), testId: 'reset-button' }]
                        : []),
                ]}
            />

            <div className="flex min-h-0 flex-1 flex-col lg:flex-row">
                <PromptSidebar groups={groups} activeSlug={prompt.slug} />

                <div className="flex min-w-0 flex-1 flex-col">
                    {suggestion !== null && (
                        <div className="border-b border-hair bg-accent-soft px-4 py-2 text-[12.5px]" data-testid="prompt-suggestion">
                            <strong className="font-semibold">Suggested change: {suggestion.title}.</strong> {suggestion.content === null ? 'The prompt changed since the suggestion was made, so apply the edit by hand.' : 'The editor holds the prompt with the change made. Check it, then save.'}
                            <span className="mt-0.5 block text-muted">{suggestion.why}</span>
                        </div>
                    )}
                    <div className="flex flex-col gap-1 border-b border-hair px-4 py-2">
                        <div className="flex flex-wrap items-center gap-2">
                            <span className="text-[13px] font-medium">{prompt.label}</span>
                            <Badge>{prompt.type}</Badge>
                            {prompt.customized && <Badge tone="accent">Customized</Badge>}
                            {form.errors.content && (
                                <span className="text-[11px] text-fail" data-testid="save-message">
                                    {form.errors.content}
                                </span>
                            )}
                            {prompt.variables.length > 0 && (
                                <>
                                    <span className="ml-4 text-[11px] text-faint">Variables</span>
                                    {prompt.variables.map((v) => (
                                        <code key={v} className="rounded-chip bg-panel-2 px-1.5 py-0.5 font-mono text-[11px] text-muted">
                                            ${v}
                                        </code>
                                    ))}
                                </>
                            )}
                            {warnings.unknown.length > 0 && (
                                <span className="ml-auto flex items-center gap-1.5 text-[11px] text-fail">
                                    <AlertTriangle size={12} /> Unknown variables in prompt: {warnings.unknown.map((v) => `$${v}`).join(', ')}
                                </span>
                            )}
                            {warnings.unknown.length === 0 && warnings.unused.length > 0 && (
                                <span className="ml-auto flex items-center gap-1.5 text-[11px] text-warn">
                                    <AlertTriangle size={12} /> Unused variables: {warnings.unused.map((v) => `$${v}`).join(', ')}
                                </span>
                            )}
                        </div>
                        {prompt.description && <p className="text-[11px] text-muted" data-testid="prompt-description">{prompt.description}</p>}
                    </div>

                    <div className="flex items-center gap-1 border-b border-hair px-3 py-1.5 lg:hidden" role="tablist" aria-label="Editor or preview" data-testid="prompt-pane-toggle">
                        <button
                            type="button"
                            role="tab"
                            aria-selected={pane === 'edit'}
                            onClick={() => setPane('edit')}
                            data-testid="prompt-pane-edit"
                            className={cn('rounded-chip px-2 py-0.5 text-[11px]', pane === 'edit' ? 'bg-accent-soft text-accent-text' : 'text-faint hover:text-body')}
                        >
                            Edit
                        </button>
                        <button
                            type="button"
                            role="tab"
                            aria-selected={pane === 'preview'}
                            onClick={() => setPane('preview')}
                            data-testid="prompt-pane-preview"
                            className={cn('rounded-chip px-2 py-0.5 text-[11px]', pane === 'preview' ? 'bg-accent-soft text-accent-text' : 'text-faint hover:text-body')}
                        >
                            Preview
                        </button>
                    </div>

                    <div className="grid min-h-0 flex-1 grid-cols-1 lg:grid-cols-[1fr_minmax(320px,40%)]">
                        <div
                            className={cn('min-h-0 border-b border-hair lg:border-r lg:border-b-0', pane !== 'edit' && 'max-lg:hidden')}
                            data-testid="prompt-editor"
                        >
                            {showDiff ? (
                                <div className="flex h-full min-h-0 flex-col" data-testid="prompt-diff">
                                    <div className="grid grid-cols-2 border-b border-hair bg-sidebar text-[11px] font-semibold uppercase tracking-wide text-faint">
                                        <div className="min-w-0 px-3 py-1.5">Shipped default</div>
                                        <div className="min-w-0 border-l border-hair px-3 py-1.5">Current draft</div>
                                    </div>
                                    <DiffEditor before={prompt.defaultContent} after={content} />
                                </div>
                            ) : (
                                <CodeEditor value={content} onChange={setContent} variables={prompt.variables} onSave={save} wrapLines data-testid="prompt-editor-surface" />
                            )}
                        </div>

                        <div className={cn('flex min-h-0 flex-col', pane !== 'preview' && 'max-lg:hidden')} data-testid="prompt-preview">
                            <PreviewPane preview={preview} loading={previewLoading} fixtures={fixtures} fixtureIndex={fixtureIndex} onFixtureChange={setFixtureIndex} />
                        </div>
                    </div>
                </div>
            </div>

            <HistoryDialog open={showHistory} onOpenChange={setShowHistory} label={prompt.label} versions={versions} onLoad={loadVersion} />

            <ConfirmDialog
                open={showReset}
                onOpenChange={setShowReset}
                title="Reset to default?"
                body="This discards your customized content and restores the shipped default. Saved versions are kept -- you can restore an edit from History later."
                confirmLabel="Reset"
                destructive
                busy={resetBusy}
                confirmTestId="reset-confirm"
                onConfirm={resetToDefault}
            />
        </>
    );
}

Index.layout = (page: ReactNode) => <AppLayout>{page}</AppLayout>;
