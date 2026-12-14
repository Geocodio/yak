export type BoardView = { open: string[]; timeline: 'chart' | 'table' | null; /** The waiting texts the person has met, so a revisit does not open a closed row for them again. */ known?: string[] };

/** Which rows are open, per thread, for as long as the page lives: a visit to a sub-thread and back finds them as they were. */
const views = new Map<string, BoardView>();

export const rememberedView = (threadId: string): BoardView | undefined => views.get(threadId);

export const rememberView = (threadId: string, view: BoardView): void => void views.set(threadId, view);
