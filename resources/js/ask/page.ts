import type { AskPage } from './askStore';

/** The page the person has open, as Yak hears it with a question. */
export function currentPage(): AskPage {
    const { pathname, search } = window.location;
    const path = `${pathname}${search}`;

    return { path: path.length <= 500 ? path : pathname.slice(0, 500), title: document.title.replace(/ · [^·]*$/, '') };
}
