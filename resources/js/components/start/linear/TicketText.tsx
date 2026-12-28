import { useEffect, useRef, type MouseEvent } from 'react';
import { Prose } from '@/components/Prose';

const WAIT_MS = 1000;
const MAX_TRIES = 20;

/** What stands in the place of an image that did not load. */
function failedNotice(onRetry: () => void): HTMLElement {
    const notice = document.createElement('span');
    notice.className = 'linear-image-failed';
    notice.setAttribute('role', 'status');
    const text = document.createElement('span');
    text.textContent = 'This image did not load.';
    const button = document.createElement('button');
    button.type = 'button';
    button.textContent = 'Try again';
    button.addEventListener('click', onRetry);
    notice.append(text, button);

    return notice;
}

/** Loads each image of the text. Linear gives them to Yak only, so a job downloads one while the server answers 202. */
function loadImages(container: HTMLElement, signal: AbortSignal): void {
    const load = async (image: HTMLImageElement, url: string, isRetry = false, tries = 1): Promise<void> => {
        const fail = () => {
            image.hidden = true;
            const notice = failedNotice(() => {
                notice.remove();
                image.hidden = false;
                void load(image, url, true);
            });
            image.after(notice);
        };

        try {
            const response = await fetch(isRetry ? `${url}?retry=1` : url, { credentials: 'same-origin', signal });

            if (response.status === 202 && tries < MAX_TRIES) {
                setTimeout(() => !signal.aborted && void load(image, url, false, tries + 1), WAIT_MS);
            } else if (response.status === 200) {
                image.src = url;
            } else {
                fail();
            }
        } catch {
            if (!signal.aborted) {
                fail();
            }
        }
    };

    container.querySelectorAll<HTMLImageElement>('img[data-linear-image]:not([src])').forEach((image) => void load(image, image.dataset.linearImage ?? ''));
}

/** Text of a ticket the way Linear shows it. A link to a ticket that is on the list opens it here. */
export function TicketText({ html, className, onOpen }: { html: string; className?: string; onOpen: (identifier: string) => boolean }) {
    const containerRef = useRef<HTMLDivElement>(null);

    useEffect(() => {
        const container = containerRef.current;
        const controller = new AbortController();

        if (container !== null) {
            loadImages(container, controller.signal);
        }

        return () => {
            controller.abort();
            container?.querySelectorAll('.linear-image-failed').forEach((notice) => notice.remove());
        };
    }, [html]);

    const followLink = (event: MouseEvent) => {
        const link = (event.target as Element).closest<HTMLElement>('a[data-linear-ticket]');

        if (link !== null && !event.metaKey && !event.ctrlKey && !event.shiftKey && onOpen(link.dataset.linearTicket ?? '')) {
            event.preventDefault();
        }
    };

    return (
        <div ref={containerRef} onClick={followLink}>
            <Prose html={html} className={className === undefined ? 'linear-text' : `linear-text ${className}`} />
        </div>
    );
}
