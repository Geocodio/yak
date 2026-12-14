/** Puts the cursor at the end of what the person already typed in the message box of the page. */
export function focusComposerInput(): void {
    const input = document.querySelector<HTMLTextAreaElement>('[data-testid="thread-composer-input"]');

    if (input === null || input.disabled) {
        return;
    }

    input.focus();
    input.setSelectionRange(input.value.length, input.value.length);
}
