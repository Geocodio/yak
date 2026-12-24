import { Button, cn } from '@geocodio/console-ui';
import { useEffect, useRef, useState, type ReactNode } from 'react';
import { AttachButton, AttachmentDropOverlay, DraftAttachments } from '@/components/attachments/Attachments';
import { useAttachmentDraft } from '@/components/attachments/useAttachmentDraft';
import { useReportWriting } from '@/threads/output/pageWriting';

/** The most characters a note body may hold; the notes route refuses more. */
const MAX_BODY_CHARACTERS = 2000;

type Props = {
    /** The place in words, such as `New note · lines 22 to 24`. */
    label: string;
    /** `isSentNow` is true for Send now: the note goes to the thread at once instead of waiting on the list. `files` are the attached files. */
    onSave: (body: string, isSentNow: boolean, files: File[]) => Promise<void>;
    onCancel: () => void;
    initialBody?: string;
    saveLabel?: string;
    /** Offers Send now next to the save button. */
    canSendNow?: boolean;
    /** Lets the person attach files by the paperclip, a paste or a drop, as in a reply. */
    canAttach?: boolean;
    /** Called with the whole text on every change. */
    onBodyChange?: (body: string) => void;
    className?: string;
};

/** The box a person writes a note in. Nothing is stored until it is saved. */
export function NoteEditor({ label, onSave, onCancel, initialBody = '', saveLabel = 'Add to list', canSendNow = false, canAttach = false, onBodyChange, className }: Props) {
    const [body, setBody] = useState(initialBody);
    const [saving, setSaving] = useState<'list' | 'now' | null>(null);
    const [error, setError] = useState<string | null>(null);
    const field = useRef<HTMLTextAreaElement>(null);
    const files = useRef<File[]>([]);
    const canSave = body.trim() !== '' && saving === null;

    useEffect(() => field.current?.focus(), []);
    useReportWriting(true);

    const save = async (isSentNow = false): Promise<void> => {
        if (!canSave) {
            return;
        }
        setSaving(isSentNow ? 'now' : 'list');
        setError(null);

        try {
            await onSave(body.trim(), isSentNow, files.current);
        } catch (failure) {
            setError(failure instanceof Error ? failure.message : 'The note was not saved. Try again.');
            setSaving(null);
        }
    };

    const textarea = (
        <textarea
            ref={field}
            value={body}
            onChange={(event) => {
                setBody(event.target.value);
                onBodyChange?.(event.target.value);
            }}
            onKeyDown={(event) => {
                if (event.key === 'Escape') {
                    event.preventDefault();
                    onCancel();
                } else if (event.key === 'Enter' && (event.metaKey || event.ctrlKey)) {
                    event.preventDefault();
                    void save();
                }
            }}
            maxLength={MAX_BODY_CHARACTERS}
            rows={3}
            placeholder="Leave a note for Yak"
            aria-label="Note for Yak"
            className="w-full resize-none rounded-control border border-hair bg-panel px-2 py-1.5 text-[12.5px] text-body outline-none placeholder:text-faint focus:border-accent"
            data-testid="note-editor-body"
        />
    );
    const errorLine = error !== null && (
        <p className="text-[12px] text-fail" role="alert" data-testid="note-editor-error">
            {error}
        </p>
    );
    const actions = (
        <>
            <Button variant="secondary" className="h-7" onClick={onCancel} data-testid="note-editor-cancel">
                Cancel
            </Button>
            {canSendNow && (
                <Button variant="secondary" className="h-7" disabled={!canSave} pending={saving === 'now'} onClick={() => void save(true)} data-testid="note-editor-send-now">
                    Send now
                </Button>
            )}
            <Button variant="primary" className="h-7" disabled={!canSave} pending={saving === 'list'} onClick={() => void save()} data-testid="note-editor-save">
                {saveLabel}
            </Button>
        </>
    );

    return (
        <div className={cn('flex w-[300px] max-w-full flex-col gap-2 font-sans text-[12.5px]', className)} data-testid="note-editor" onKeyDown={(event) => event.stopPropagation()}>
            <div className="flex items-baseline gap-2">
                <span className="font-medium text-body">{label}</span>
                {initialBody === '' && <span className="ml-auto text-[11px] text-faint">draft</span>}
            </div>
            {canAttach ? (
                <WithAttachments field={textarea} errorLine={errorLine} actions={actions} isSaving={saving !== null} onFilesChange={(next) => {
                        files.current = next;
                    }} />
            ) : (
                <>
                    {textarea}
                    {errorLine}
                    <div className="flex justify-end gap-2">{actions}</div>
                </>
            )}
        </div>
    );
}

type WithAttachmentsProps = { field: ReactNode; errorLine: ReactNode; actions: ReactNode; isSaving: boolean; onFilesChange: (files: File[]) => void };

/**
 * The field and buttons of a note box that takes files, as a reply does: the paperclip, a paste or a drop. Its own
 * component, because the draft reads the page's limits and a note box drawn outside the page (the source editor's) cannot.
 */
function WithAttachments({ field, errorLine, actions, isSaving, onFilesChange }: WithAttachmentsProps) {
    const draft = useAttachmentDraft();
    const { items } = draft;

    useEffect(() => {
        onFilesChange(items.map((item) => item.file));
    }, [items, onFilesChange]);

    return (
        <>
            <div className="relative" onPaste={draft.onPaste} {...draft.dropzoneProps}>
                <AttachmentDropOverlay draft={draft} />
                {field}
            </div>
            <DraftAttachments draft={draft} errors={{}} progress={null} />
            {errorLine}
            <div className="flex justify-end gap-2">
                <AttachButton draft={draft} disabled={isSaving} className="mr-auto" />
                {actions}
            </div>
        </>
    );
}
