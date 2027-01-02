import { router } from '@inertiajs/react';
import { sectionUrl } from '@/components/system/SystemShell';

/**
 * Reads the values again in the background. No error of it opens over the page: a server that left the configuration
 * leads back to the list, and a failure keeps the old values and is told to `setIsStale`.
 */
export function reloadServers(setIsStale?: (isStale: boolean) => void): void {
    router.reload({
        only: ['servers', 'awakeSlots', 'copies', 'controls', 'routing'],
        onSuccess: () => setIsStale?.(false),
        onHttpException: (response) => {
            if (response.status === 404) {
                router.visit(sectionUrl('/servers'));

                return false;
            }

            if (response.status >= 500) {
                setIsStale?.(true);

                return false;
            }

            // An ended session and such are the app's to handle.
            return true;
        },
        onNetworkError: () => {
            setIsStale?.(true);

            return false;
        },
    });
}
