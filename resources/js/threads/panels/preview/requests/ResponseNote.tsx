import { NoteEditor } from '@/threads/notes/NoteEditor';
import type { ThreadNotesHandle } from '@/threads/notes/useThreadNotes';
import { statusWords } from '@/threads/api-requests/responseWords';
import type { ApiResponseItem } from '@/types/api-requests';

/** Whether a key press happens where a person is typing: a field, a CodeMirror editor or an editable element. */
export function isTypingTarget(target: EventTarget | null): boolean {
    return target instanceof HTMLElement && (target.isContentEditable || ['INPUT', 'TEXTAREA', 'SELECT'].includes(target.tagName) || target.closest('.cm-editor, [contenteditable]:not([contenteditable="false"])') !== null);
}

type Props = {
    response: ApiResponseItem;
    notes: ThreadNotesHandle;
    onClose: () => void;
};

/** The note box under the response's header. The browser sends only the response's id: Yak reads the rest from its own copy. */
export function ResponseNote({ response, notes, onClose }: Props) {
    const place = `${response.method} ${response.path}, ${response.status === null ? 'no answer' : statusWords(response.status)}`;

    return (
        <div className="flex flex-col gap-1.5 rounded-card border border-hair bg-panel-2/40 p-2.5" data-testid="api-response-note">
            <NoteEditor
                label={`New note · ${place}`}
                canSendNow
                onCancel={onClose}
                onSave={async (body, isSentNow) => {
                    await notes.add({ body, surface: 'api_response', anchor: { responseId: response.id } }, isSentNow);
                    onClose();
                }}
            />
            <p className="text-[12px] text-muted">Yak gets the request and this response with your note.</p>
        </div>
    );
}
