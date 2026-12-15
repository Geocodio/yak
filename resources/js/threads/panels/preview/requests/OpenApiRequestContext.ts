import { createContext, useContext } from 'react';

type OpenApiRequest = (requestId: string) => void;

/** Opens Preview on Requests with one request selected; the thread page provides it. Without a provider it does nothing. */
export const OpenApiRequestContext = createContext<OpenApiRequest>(() => undefined);

/** What a card or a note that names an API request calls when it is clicked. */
export function useOpenApiRequest(): OpenApiRequest {
    return useContext(OpenApiRequestContext);
}
