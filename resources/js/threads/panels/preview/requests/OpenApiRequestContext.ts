import { createContext, useContext } from 'react';

type OpenApiRequest = (requestId: string, responseId?: string, threadId?: string, app?: string, compareWithId?: string) => void;

/** Opens Preview on Requests with one request selected, and one of its responses when an id is given, in a sub-thread's Preview when a thread id other than the page's is given, on the named preview app when one is given, and on Compare with the response of that id when `compareWithId` is given; the thread page provides it. Without a provider it does nothing. */
export const OpenApiRequestContext = createContext<OpenApiRequest>(() => undefined);

/** What a card or a note that names an API request or response calls when it is clicked. */
export function useOpenApiRequest(): OpenApiRequest {
    return useContext(OpenApiRequestContext);
}
