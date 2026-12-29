import type { AskPage } from './askStore';

/** Whether the person is in the middle of a text, so that nothing may take the focus from it. */
export const isTyping = (): boolean => document.activeElement instanceof HTMLTextAreaElement && document.activeElement.value !== '';

/** The page the person has open, as Yak hears it with a question. */
export function currentPage(): AskPage {
    const { pathname, search } = window.location;
    const path = `${pathname}${search}`;

    return { path: path.length <= 500 ? path : pathname.slice(0, 500), title: document.title.replace(/ · [^·]*$/, '') };
}
