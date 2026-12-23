import { threadIdOfUrl } from '../components/shell/threadUrl.ts';

/** True when `href` is the page of a thread, and not of the thread that the page at `current` shows. */
export function isOtherThread(href: string, current: string): boolean {
    const url = new URL(href, current);
    const here = new URL(current);
    const threadId = threadIdOfUrl(url.pathname);

    return threadId !== null && url.pathname === `/threads/${threadId}` && url.origin === here.origin && url.pathname !== here.pathname;
}
