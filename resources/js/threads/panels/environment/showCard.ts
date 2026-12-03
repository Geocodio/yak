/** Scrolls the conversation to the card matching `selector`, and plays its video when asked. */
export function showCard(selector: string, onShowConversation: (() => void) | undefined, shouldPlay = false): void {
    onShowConversation?.();

    // The conversation may only mount once the phone switches tabs to it.
    requestAnimationFrame(() => {
        const card = document.querySelector<HTMLElement>(selector);

        if (card === null) {
            return;
        }

        card.scrollIntoView({ behavior: 'smooth', block: 'center' });

        if (shouldPlay) {
            void card.querySelector('video')?.play().catch(() => undefined);
        }
    });
}
