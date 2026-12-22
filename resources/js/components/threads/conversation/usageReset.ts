/** "Resets at 1:00 PM" today, "Resets Fri at 1:00 PM" on another day. */
export function resetLabel(resetsAt: string, now: Date = new Date()): string {
    const reset = new Date(resetsAt);
    const time = reset.toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' });

    return reset.toDateString() === now.toDateString() ? `Resets at ${time}` : `Resets ${reset.toLocaleDateString([], { weekday: 'short' })} at ${time}`;
}
