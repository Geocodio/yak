import type { GivenProjectFile } from '@/types/projects';

/** Who read a file that this thread gave. */
export const usedBy = ({ usedByTitle, usedByCount }: GivenProjectFile): string => {
    if (usedByCount === 0) {
        return 'Ready for the other threads';
    }

    return usedByTitle === null ? `Used by ${usedByCount} ${usedByCount === 1 ? 'thread' : 'threads'}` : `Used by ${usedByTitle}${usedByCount > 1 ? ` and ${usedByCount - 1} more` : ''}`;
};
