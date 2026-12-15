import { createContext, useContext } from 'react';

/**
 * Whether the dock has finished opening, so its views have their final width. A view that measures its content, such as the output stage
 * scrolling to a pin, waits for it: a measure taken while the dock still grows from nothing is wrong once it is open. Outside the dock a
 * view is always settled.
 */
export const DockSettledContext = createContext(true);

export function useIsDockSettled(): boolean {
    return useContext(DockSettledContext);
}
