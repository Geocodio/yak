import { useForm } from '@inertiajs/react';
import { Button, cn } from '@geocodio/console-ui';
import { FileText, Lock, Plus, Upload } from 'lucide-react';
import { useRef, useState, type ReactNode } from 'react';
import { CodeEditor } from '@/components/editor/CodeEditor';
import { addRule, rulesLeft } from '@/lib/agentsMd';
import { formatCount, formatWhen } from '@/lib/format';
import { useLeaveGuard } from '@/lib/useLeaveGuard';
import { update } from '@/routes/settings/agents-md';
import type { AgentsMdFile, AgentsMdScope } from '@/types/agentsMd';

const COPY: Record<AgentsMdScope, { title: string; scope: string }> = {
    team: { title: 'Team AGENTS.md', scope: 'Used in every thread, for everyone. PR reviews follow only the repository.' },
    personal: { title: 'Your AGENTS.md', scope: 'Used in every thread you start, also when a teammate writes in it. Teammates can ask Yak to show it, so leave out secrets.' },
};

function Suggestions({ title, rules, onAdd }: { title: string; rules: string[]; onAdd: (rule: string) => void }) {
    return rules.length === 0 ? null : (
        <div className="flex flex-col gap-2.5" data-testid="agents-md-suggestions">
            <h3 className="text-[13px] font-semibold">{title}</h3>
            <div className="flex flex-wrap gap-2">
                {rules.map((rule) => (
                    <button key={rule} type="button" onClick={() => onAdd(rule)} className="flex cursor-pointer items-center gap-1.5 rounded-control border border-hair-strong bg-panel px-3 py-1.5 text-left text-[12.5px] hover:border-accent hover:bg-accent-soft">
                        <Plus size={13} aria-hidden className="shrink-0 text-accent-text" /> {rule}
                    </button>
                ))}
            </div>
        </div>
    );
}

/** One AGENTS.md file: a start for an empty one, then the editor. Someone who may not edit it reads it. */
export function AgentsMdFileCard({ scope, file, canEdit, maxLength, isShown }: { scope: AgentsMdScope; file: AgentsMdFile; canEdit: boolean; maxLength: number; isShown: boolean }) {
    // `editedAt` is the version this draft started from, so the server can refuse to overwrite a newer one.
    const form = useForm({ text: file.text, editedAt: file.editedAt });
    const [savedText, setSavedText] = useState(file.text);
    const [isWriting, setIsWriting] = useState(file.text !== '');
    const [isDropTarget, setIsDropTarget] = useState(false);
    const [fileError, setFileError] = useState<string | null>(null);
    const picker = useRef<HTMLInputElement>(null);
    const isDirty = form.data.text !== savedText;
    const { dialog } = useLeaveGuard(isDirty);
    const { title, scope: scopeText } = COPY[scope];
    const isTooLong = form.data.text.length > maxLength;
    const error = fileError ?? form.errors.text;

    const write = (text: string) => {
        form.setData('text', text);
        form.clearErrors();
        setFileError(null);
        setIsWriting(true);
    };

    const read = async (chosen: File | undefined) => {
        if (chosen === undefined) {
            return;
        }

        const text = chosen.size > maxLength * 4 ? null : (await chosen.text()).replaceAll(/\r\n?/g, '\n').trim();

        if (text === null || text.length > maxLength || text.includes('\0')) {
            setFileError(`Yak could not import ${chosen.name}. It must be a text file of at most ${formatCount(maxLength)} characters.`);
        } else {
            write(text);
        }
    };

    const save = () => {
        if (!isDirty || isTooLong || form.processing) {
            return;
        }

        const sent = form.data.text;
        form.put(update.url(scope), {
            preserveScroll: true,
            onSuccess: (page) => {
                const saved = (page.props as unknown as { agentsMd: Record<AgentsMdScope, AgentsMdFile> }).agentsMd[scope];
                setSavedText(saved.text);
                // What was typed while the save ran stays as a new change.
                form.setData((current) => ({ text: current.text === sent ? saved.text : current.text, editedAt: saved.editedAt }));
            },
        });
    };

    const discard = () => {
        write(savedText);
        setIsWriting(savedText !== '');
    };

    const card = (children: ReactNode) => <section aria-label={title} className="overflow-hidden rounded-card border border-hair-strong bg-panel shadow-card">{children}</section>;
    const header = (action: ReactNode) => (
        <div className="flex flex-wrap items-center justify-between gap-x-4 gap-y-2.5 border-b border-hair px-4 py-3.5">
            <div className="min-w-0 flex-1 basis-64">
                <h2 className="flex items-center gap-2 text-[14px] font-semibold"><FileText size={15} aria-hidden /> {title}</h2>
                <p className="mt-0.5 text-[12.5px] leading-relaxed text-muted">{scopeText}</p>
            </div>
            {action}
        </div>
    );
    const status = (
        <div className="flex flex-wrap justify-between gap-x-3 border-t border-hair bg-app px-4 py-2 text-[12px] text-muted">
            <span>{file.editedAt === null ? 'Not saved yet' : `Edited ${file.editedBy === null ? '' : `by ${file.editedBy}, `}${formatWhen(file.editedAt)}`}</span>
            <span className={cn('tabular-nums', isTooLong && 'font-medium text-fail')}>{formatCount(form.data.text.length)} of {formatCount(maxLength)} characters</span>
        </div>
    );

    if (!canEdit) {
        return (
            <div hidden={!isShown}>
                {card(
                    <>
                        {header(<span className="flex items-center gap-1.5 text-[12.5px] text-muted"><Lock size={13} aria-hidden /> Admins can edit</span>)}
                        {file.text === '' ? (
                            <p className="px-4 py-10 text-center text-[13px] text-muted">The team has no rules yet. An admin can add them.</p>
                        ) : (
                            <>
                                <pre tabIndex={0} aria-label={title} className="max-h-[420px] overflow-y-auto whitespace-pre-wrap break-words bg-app px-4 py-3.5 font-mono text-[12.5px] leading-relaxed">{file.text}</pre>
                                {status}
                            </>
                        )}
                    </>,
                )}
            </div>
        );
    }

    return (
        <div hidden={!isShown} className={cn('flex-col gap-5', isShown && 'flex')} data-testid={`agents-md-${scope}`}>
            <input ref={picker} type="file" accept=".md,.markdown,.txt,text/*" className="hidden" aria-label={`Import ${title}`} onChange={(event) => { void read(event.target.files?.[0]); event.target.value = ''; }} />

            {isWriting ? (
                <>
                    {card(
                        <>
                            {header(<Button onClick={() => picker.current?.click()}><Upload size={14} aria-hidden /> Import file</Button>)}
                            <div className="h-[280px]">
                                <CodeEditor value={form.data.text} onChange={(text) => { form.setData('text', text); form.clearErrors(); setFileError(null); }} onSave={save} languageExtensions={[]} ariaLabel={title} data-testid={`agents-md-editor-${scope}`} />
                            </div>
                            {status}
                            {error && <p role="alert" className="border-t border-hair px-4 py-2.5 text-[12.5px] text-fail">{error}</p>}
                            <div className="flex flex-wrap items-center justify-between gap-2.5 border-t border-hair px-4 py-3">
                                <span className="flex-1 basis-64 text-[12.5px] text-muted">New threads use a change at once. Open threads get it when their session restarts.</span>
                                <span className="flex gap-2">
                                    <Button disabled={!isDirty || form.processing} onClick={discard}>Discard</Button>
                                    <Button variant="primary" disabled={!isDirty || isTooLong} pending={form.processing} onClick={save}>Save</Button>
                                </span>
                            </div>
                        </>,
                    )}
                    <Suggestions title="Add a rule" rules={rulesLeft(scope, form.data.text)} onAdd={(rule) => write(addRule(form.data.text, rule))} />
                </>
            ) : (
                card(
                    <>
                        {header(null)}
                        <div className="flex flex-col gap-5 p-4">
                            <div
                                onDragOver={(event) => { event.preventDefault(); setIsDropTarget(true); }}
                                onDragLeave={() => setIsDropTarget(false)}
                                onDrop={(event) => { event.preventDefault(); setIsDropTarget(false); void read(event.dataTransfer.files[0]); }}
                                className={cn('flex flex-col items-center gap-1.5 rounded-card border border-dashed px-5 py-10 text-center', isDropTarget ? 'border-accent bg-accent-soft' : 'border-hair-strong bg-app')}
                                data-testid={`agents-md-drop-${scope}`}
                            >
                                <FileText size={26} aria-hidden className="text-accent-text" />
                                <h3 className="mt-1 text-[15px] font-semibold">Bring the rules you already use</h3>
                                <p className="max-w-[400px] text-[13px] leading-relaxed text-muted">Drop a CLAUDE.md or AGENTS.md here. On your computer it is usually <span className="whitespace-nowrap font-mono text-[12px] text-body">~/.claude/CLAUDE.md</span></p>
                                <div className="mt-2.5 flex flex-wrap justify-center gap-2">
                                    <Button variant="primary" onClick={() => picker.current?.click()}><Upload size={14} aria-hidden /> Choose file</Button>
                                    <Button onClick={() => setIsWriting(true)}>Write it here</Button>
                                </div>
                                {error && <p role="alert" className="mt-2 text-[12.5px] text-fail">{error}</p>}
                            </div>
                            <Suggestions title="Or start with a rule" rules={rulesLeft(scope, '')} onAdd={(rule) => write(addRule('', rule))} />
                        </div>
                    </>,
                )
            )}
            {dialog}
        </div>
    );
}
