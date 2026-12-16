import { createContext, useContext } from 'react';

/** Opens the thread's Preview panel on a page of the running app; null where no panel can open, such as an embed. */
export const OpenPreviewPageContext = createContext<((path: string) => void) | null>(null);

export function useOpenPreviewPage(): ((path: string) => void) | null {
    return useContext(OpenPreviewPageContext);
}
