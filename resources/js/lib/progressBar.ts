import { progress, router } from '@inertiajs/react';

/** A short delay keeps fast visits from flashing the bar, while a slow phone round trip still shows it well before a second tap. */
const SHOW_AFTER_MS = 100;

/** The longest time a timer can wait. Inertia's own start of the bar waits this long, so it never comes: the visit ends first. */
export const INERTIA_NEVER_STARTS_THE_BAR_MS = 2 ** 31 - 1;

/**
 * Starts the progress bar for the visits that show it. Inertia also starts a hidden bar for a slow reload in the background.
 * A bar that starts or ends changes the class of `<html>`, and the browser then styles every element again: on a long
 * thread, typing stops while it does.
 */
export function startProgressBarForShownVisits(): void {
    router.on('start', ({ detail: { visit } }) => {
        if (visit.showProgress) {
            showUntilFinished(visit.id);
        }
    });
}

/** Ends the bar too: Inertia ends it at most once for each visit, and a background request that finishes before the bar starts uses that up. */
function showUntilFinished(visitId: string): void {
    const timer = window.setTimeout(() => progress.start(), SHOW_AFTER_MS);
    const stopListening = router.on('finish', ({ detail: { visit } }) => {
        if (visit.id !== visitId) {
            return;
        }

        window.clearTimeout(timer);
        stopListening();

        // The visit that interrupted this one goes on with its bar.
        if (!visit.interrupted) {
            progress.finish();
        }
    });
}
