import { Kbd, type CommandPaletteItem, type CommandPaletteSection } from '@geocodio/console-ui';
import type { ClipboardEvent, DragEvent, KeyboardEvent, ReactNode } from 'react';
import { hasFiles, pastedFiles } from '@/components/attachments/useAttachmentDraft';
import type { AskMessage } from '@/types/ask';
import { ask, fillComposer, openConversation, startWork, useAsk } from './askStore';
import { askedBefore, paletteOrder, repositoryFrom, shortAnswer, type PaletteOrder } from './askText';
import { flyText } from './motion';
import { currentPage } from './page';
import { isOpen } from './progress';
import { YakHead } from './YakHead';

type Input = {
    /** False on a page without Ask Yak, and inside a step of the palette. */
    isOn: boolean;
    query: string;
    commandLabels: string[];
    /** Rows of commands and of the search, or a search that did not answer yet. */
    hasResults: boolean;
    isMac: boolean;
    input: () => HTMLInputElement | null;
    close: () => void;
};

type PaletteAsk = {
    order: PaletteOrder;
    sections: CommandPaletteSection[];
    placeholder: string | undefined;
    footer: ReactNode;
    /** Takes Cmd+Enter, which asks and opens the conversation. Says whether it did. */
    onKeyDown: (event: KeyboardEvent<HTMLInputElement>) => boolean;
    /** Files have no place in the one line of the palette, so they open the conversation. */
    onPaste?: (event: ClipboardEvent) => void;
    onDragOver?: (event: DragEvent) => void;
    onDrop?: (event: DragEvent) => void;
};

const hint = (text: string): ReactNode => <span className="inline-block max-w-[9rem] truncate align-bottom sm:max-w-[17rem]">{text}</span>;

function conversationHint(messages: AskMessage[], load: string): string {
    const fresh = messages.filter((message) => message.isNew && message.answer !== null).at(-1);
    const working = messages.find(isOpen);
    const last = messages.at(-1);

    if (fresh !== undefined) {
        return `New: ${shortAnswer(fresh.answer ?? '')}`;
    }

    if (working !== undefined) {
        return working.activity ?? 'Thinking';
    }

    return last !== undefined ? `Last: ${last.question}` : load === 'loading' ? 'Loading' : '';
}

/** What Ask Yak adds to the command palette. The palette only sends: the answer comes in the conversation. */
export function usePaletteAsk({ isOn, query, commandLabels, hasResults, isMac, input, close }: Input): PaletteAsk {
    const { messages, load, setup } = useAsk();
    const text = query.trim();

    if (!isOn) {
        return { order: 'results', sections: [], placeholder: undefined, footer: null, onKeyDown: () => false };
    }

    const sendWith = (action: () => void) => () => {
        const from = input()?.getBoundingClientRect() ?? null;
        action();
        close();
        flyText(text, from, document.querySelector('[data-testid="ask-yak"]'));
    };
    const openAt = (id?: number) => () => {
        close();
        openConversation(id);
    };
    const takeFiles = (event: ClipboardEvent | DragEvent, files: File[]) => {
        if (files.length > 0) {
            event.preventDefault();
            close();
            fillComposer(text, files);
        }
    };
    const quoted = (verb: string): ReactNode => <><strong className="font-semibold">{verb}</strong> <span className="text-muted">“{text}”</span></>;
    const askRow: CommandPaletteItem = { id: 'ask-yak', testId: 'palette-ask', label: quoted('Ask Yak'), onSelect: sendWith(() => ask(text, currentPage())) };
    const threadRow: CommandPaletteItem = {
        id: 'ask-thread',
        testId: 'palette-start-thread',
        label: quoted('Start a thread'),
        hint: setup === null ? undefined : hint(repositoryFrom(text, setup.repositories, setup.defaultRepository) ?? 'You pick the repository'),
        onSelect: sendWith(() => startWork(text, currentPage())),
    };
    const order = paletteOrder(text, commandLabels, hasResults);
    const before = text === '' ? [] : askedBefore(messages, text);
    const sections: CommandPaletteSection[] = text === ''
        ? [{ title: 'Ask Yak', items: [{ id: 'ask-conversation', testId: 'palette-conversation', label: <span className="inline-flex items-center gap-2"><YakHead isStill className="h-5 w-4" />Conversation</span>, hint: hint(conversationHint(messages, load)), onSelect: openAt() }] }]
        : [
            { title: 'Ask Yak', items: order === 'thread' ? [threadRow, askRow] : [askRow, threadRow] },
            { title: 'You asked before', items: before.map((message) => ({ id: `asked-${message.id}`, testId: `palette-asked-${message.id}`, label: message.question, hint: message.answer === null ? undefined : hint(shortAnswer(message.answer)), onSelect: openAt(message.id) })) },
        ];

    return {
        order: text === '' ? 'ask' : order,
        sections,
        placeholder: 'Search, run a command, or ask',
        footer: (
            <div className="border-t border-hair px-4 py-2 text-[12px] text-muted" data-testid="palette-ask-footer">
                {load === 'ready' && messages.length === 0 && text === '' && <p className="mb-1.5 leading-relaxed" data-testid="palette-ask-tip">Just type a question. You keep working, and the yak in the corner shows a number when it has an answer.</p>}
                <p className="flex flex-wrap justify-end gap-x-4 gap-y-1 max-sm:hidden">
                    <span className="inline-flex items-center gap-1.5">Ask and open <Kbd keys={[isMac ? '⌘' : 'Ctrl', '↵']} /></span>
                    <span className="inline-flex items-center gap-1.5">Conversation <Kbd keys={[isMac ? '⌘' : 'Ctrl', 'J']} /></span>
                    <span className="inline-flex items-center gap-1.5">Close <Kbd keys={['Esc']} /></span>
                </p>
            </div>
        ),
        onPaste: (event) => takeFiles(event, pastedFiles(event.clipboardData)),
        onDragOver: (event) => {
            if (hasFiles(event)) {
                event.preventDefault();
                // The page below marks everything but its own fields as no place to drop.
                event.stopPropagation();
                event.dataTransfer.dropEffect = 'copy';
            }
        },
        onDrop: (event) => takeFiles(event, Array.from(event.dataTransfer.files)),
        onKeyDown: (event) => {
            if (event.key !== 'Enter' || !(event.metaKey || event.ctrlKey) || event.nativeEvent.isComposing) {
                return false;
            }
            event.preventDefault();
            close();

            if (text !== '') {
                ask(text, currentPage());
            }
            openConversation();

            return true;
        },
    };
}
