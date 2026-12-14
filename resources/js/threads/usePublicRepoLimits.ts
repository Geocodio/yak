import { usePage } from '@inertiajs/react';
import type { ThreadPageData } from '@/types/threads';

/** What the button that opens a pull request says for a thread that works in a public repo. */
export const PUBLIC_PULL_REQUEST_LABEL = 'Open public pull request';

/** The limits of the thread page's thread, or undefined when it does not work in a public repo. */
export function usePublicRepoLimits(): ThreadPageData['publicRepoLimits'] {
    return usePage<ThreadPageData & Record<string, unknown>>().props.publicRepoLimits;
}
