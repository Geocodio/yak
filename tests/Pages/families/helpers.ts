import { savedPage, type Yak } from '../support/yak.ts';

// eslint-disable-next-line @typescript-eslint/no-explicit-any
type Json = any;

/** The answer of the stack address of a saved page, changed first. The page gets it at its next fetch. */
export function changeStack(yak: Yak, name: string, thread: string, change: (stack: Json) => void): Json {
    const stack = savedPage(name).answers?.[`/threads/${thread}/stack`] as Json;
    change(stack);
    yak.answer('GET', `/threads/${thread}/stack`, () => ({ json: stack }));

    return stack;
}
