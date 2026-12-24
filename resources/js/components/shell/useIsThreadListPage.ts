import { usePage } from '@inertiajs/react';
import { useMediaQuery } from '@/lib/useMediaQuery';
import type { SharedProps } from '@/types/shared';

/** Below `lg` home is the list of threads, for a person who has any. The sidebar has that list on a wider screen. */
export function useIsThreadListPage(): boolean {
    const { props, component } = usePage<SharedProps>();
    const isPhone = !useMediaQuery('(min-width: 900px)');

    return isPhone && component === 'Home/Welcome' && props.threadList?.hasAnyThreads === true;
}
