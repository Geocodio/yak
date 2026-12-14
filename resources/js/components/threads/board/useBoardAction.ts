import { router } from '@inertiajs/react';
import { useState } from 'react';

type Method = 'post' | 'patch' | 'delete';

export type BoardAction = {
    /** The name of the action that runs now; null while nothing runs. */
    pending: string | null;
    error: string | null;
    run: (name: string, method: Method, url: string, data?: Record<string, string | number | boolean | null>, onDone?: () => void) => void;
    clearError: () => void;
};

/** One action at a time, with the sentence that refused it. The page comes back with the board as it is now. */
export function useBoardAction(): BoardAction {
    const [pending, setPending] = useState<string | null>(null);
    const [error, setError] = useState<string | null>(null);

    return {
        pending,
        error,
        clearError: () => setError(null),
        run: (name, method, url, data = {}, onDone) => {
            if (pending !== null) {
                return;
            }

            setPending(name);
            setError(null);
            router.visit(url, {
                method,
                data,
                preserveScroll: true,
                preserveState: true,
                onSuccess: () => onDone?.(),
                onError: (errors) => setError(Object.values(errors).flat()[0] ?? 'That did not work. Try again.'),
                onFinish: () => setPending(null),
            });
        },
    };
}
