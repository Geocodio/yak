import { useForm } from '@inertiajs/react';
import { Button, cn } from '@geocodio/console-ui';
import { Check, Minus, PenLine, Upload } from 'lucide-react';
import { useRef, useState } from 'react';
import { CodeEditor } from '@/components/editor/CodeEditor';
import { readOutputStyle } from '@/lib/writingStyle';
import { formatCount, formatWhen } from '@/lib/format';
import { useLeaveGuard } from '@/lib/useLeaveGuard';
import { update } from '@/routes/settings/writing-style';
import type { WritingStyleChoice, WritingStyleSettings } from '@/types/agentsMd';

const CHOICES: { value: WritingStyleChoice; label: string; description: string }[] = [
    { value: 'default', label: 'Default', description: "Claude Code's normal way of writing." },
    { value: 'concise', label: 'Concise', description: 'Short replies with only what you need.' },
    { value: 'explanatory', label: 'Explanatory', description: 'Explains the choices it makes and why.' },
    { value: 'learning', label: 'Learning', description: 'Teaches as it works and leaves small parts for you to write.' },
    { value: 'custom', label: 'Your own', description: 'Write it here, or import the file from ~/.claude/output-styles.' },
];

const REACH: { applies: boolean; text: string }[] = [
    { applies: true, text: 'Replies to you in threads you start' },
    { applies: false, text: "Pull request text and commit messages keep Yak's own format" },
    { applies: true, text: 'Also when a teammate writes in your thread' },
    { applies: false, text: 'Yak checks, which follow only the repository' },
];

/** The person's writing style: a Claude Code output style for the threads they start. */
export function WritingStyleCard({ saved: initial, maxLength, isShown }: { saved: WritingStyleSettings; maxLength: number; isShown: boolean }) {
    const form = useForm({ style: initial.style, name: initial.name, text: initial.text, editedAt: initial.editedAt });
    const [saved, setSaved] = useState(initial);
    const [fileError, setFileError] = useState<string | null>(null);
    const picker = useRef<HTMLInputElement>(null);
    const isCustom = form.data.style === 'custom';
    const isDirty = form.data.style !== saved.style || form.data.name !== saved.name || form.data.text !== saved.text;
    const { dialog } = useLeaveGuard(isDirty);
    const isTooLong = form.data.text.length > maxLength;
    const errors = [fileError, form.errors.style, form.errors.name, form.errors.text].filter((error): error is string => !!error);

    const change = (data: Partial<typeof form.data>) => {
        form.setData((current) => ({ ...current, ...data }));
        form.clearErrors();
        setFileError(null);
    };

    const read = async (chosen: File | undefined) => {
        if (chosen === undefined) {
            return;
        }

        const style = chosen.size > maxLength * 4 ? null : readOutputStyle(await chosen.text());

        if (style === null || style.text.length > maxLength || style.text.includes('\0')) {
            setFileError(`Yak could not import ${chosen.name}. It must be a text file of at most ${formatCount(maxLength)} characters.`);
        } else {
            change({ style: 'custom', text: style.text, name: style.name ?? (form.data.name || chosen.name.replace(/\.(md|markdown|txt)$/i, '')) });
        }
    };

    const save = () => {
        if (!isDirty || isTooLong || form.processing) {
            return;
        }

        form.put(update.url(), {
            preserveScroll: true,
            onSuccess: (page) => {
                const stored = (page.props as unknown as { agentsMd: { writingStyle: WritingStyleSettings } }).agentsMd.writingStyle;
                setSaved(stored);
                form.setData({ style: stored.style, name: stored.name, text: stored.text, editedAt: stored.editedAt });
            },
        });
    };

    return (
        <section hidden={!isShown} aria-label="Your writing style" className="overflow-hidden rounded-card border border-hair-strong bg-panel shadow-card" data-testid="writing-style">
            <input ref={picker} type="file" accept=".md,.markdown,.txt,text/*" className="hidden" aria-label="Import output style" onChange={(event) => { void read(event.target.files?.[0]); event.target.value = ''; }} />

            <div className="flex flex-wrap items-center justify-between gap-x-4 gap-y-2.5 border-b border-hair px-4 py-3.5">
                <div className="min-w-0 flex-1 basis-64">
                    <h2 id="writing-style" className="flex items-center gap-2 text-[14px] font-semibold"><PenLine size={15} aria-hidden /> Your writing style</h2>
                    <p className="mt-0.5 text-[12.5px] leading-relaxed text-muted">How Yak writes its replies to you, in every thread you start. It works like an output style in Claude Code, so you can bring the one you use there.</p>
                </div>
                <Button onClick={() => picker.current?.click()}><Upload size={14} aria-hidden /> Import output style</Button>
            </div>

            <div role="radiogroup" aria-label="Writing style" className="grid gap-2.5 p-4 sm:grid-cols-[repeat(auto-fill,minmax(190px,1fr))]">
                {CHOICES.map((choice) => (
                    <label
                        key={choice.value}
                        className={cn(
                            'flex cursor-pointer flex-col gap-0.5 rounded-card border px-3 py-2.5',
                            form.data.style === choice.value ? 'border-accent bg-accent-soft ring-1 ring-accent' : 'border-hair-strong hover:border-accent',
                        )}
                    >
                        <span className="flex items-center gap-2 text-[13px] font-semibold">
                            <input type="radio" name="writing-style" value={choice.value} checked={form.data.style === choice.value} onChange={() => change({ style: choice.value })} className="accent-[var(--accent)]" />
                            {choice.label}
                        </span>
                        <span className="text-[12px] text-muted">{choice.description}</span>
                    </label>
                ))}
            </div>

            {isCustom && (
                <div className="border-t border-hair">
                    <label className="flex items-center gap-2 px-4 py-2.5 text-[12.5px] font-semibold">
                        Name
                        <input
                            value={form.data.name}
                            onChange={(event) => change({ name: event.target.value })}
                            maxLength={40}
                            className="w-56 rounded-control border border-hair-strong bg-panel px-2.5 py-1 font-normal"
                            data-testid="writing-style-name"
                        />
                    </label>
                    <div className="h-[220px] border-t border-hair">
                        <CodeEditor value={form.data.text} onChange={(text) => change({ text })} onSave={save} languageExtensions={[]} ariaLabel="Your own writing style" data-testid="writing-style-editor" />
                    </div>
                </div>
            )}

            <div className="flex flex-wrap justify-between gap-x-3 border-t border-hair bg-app px-4 py-2 text-[12px] text-muted">
                <span>{saved.editedAt === null ? 'Not saved yet' : `Edited ${formatWhen(saved.editedAt)}`}</span>
                {isCustom && <span className={cn('tabular-nums', isTooLong && 'font-medium text-fail')}>{formatCount(form.data.text.length)} of {formatCount(maxLength)} characters</span>}
            </div>

            {errors.map((error) => <p key={error} role="alert" className="border-t border-hair px-4 py-2.5 text-[12.5px] text-fail">{error}</p>)}

            <ul className="grid gap-x-5 gap-y-1.5 border-t border-hair px-4 py-3 text-[12.5px] sm:grid-cols-2">
                {REACH.map(({ applies, text }) => (
                    <li key={text} className="flex items-baseline gap-2">
                        {applies ? <Check size={13} aria-label="Yes" className="shrink-0 translate-y-0.5 text-ok" /> : <Minus size={13} aria-label="No" className="shrink-0 translate-y-0.5 text-muted" />}
                        {text}
                    </li>
                ))}
            </ul>

            <div className="flex flex-wrap items-center justify-between gap-2.5 border-t border-hair px-4 py-3">
                <span className="flex-1 basis-64 text-[12.5px] text-muted">New threads use a change at once. Open threads get it when their session restarts.</span>
                <span className="flex gap-2">
                    <Button disabled={!isDirty || form.processing} onClick={() => change({ style: saved.style, name: saved.name, text: saved.text })}>Discard</Button>
                    <Button variant="primary" disabled={!isDirty || isTooLong} pending={form.processing} onClick={save}>Save</Button>
                </span>
            </div>
            {dialog}
        </section>
    );
}
