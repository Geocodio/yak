import { useEffect, useRef, useState } from 'react';
import { fetchJsonWithRetry } from '@/lib/fetchJsonWithRetry';
import { search } from '@/routes/palette';
import type { PaletteGitHubPullRequest, PaletteSearchDoc, PaletteSearchPullRequest, PaletteSearchRepository, PaletteSearchResults, PaletteSearchThread } from '@/types/paletteSearch';
import { latestOnly } from './latestOnly';

const DEBOUNCE_MILLISECONDS = 150;
const MINIMUM_CHARACTERS = 2;
/** The server refuses a longer query, which is a question for Ask Yak rather than a name. */
const MAXIMUM_CHARACTERS = 100;
/** How often, and how many times, to ask again while the server reads GitHub for a pull request number. */
const GITHUB_POLL_MILLISECONDS = 1000;
const GITHUB_POLL_LIMIT = 15;

type Results = { threads: PaletteSearchThread[]; repositories: PaletteSearchRepository[]; pullRequests: PaletteSearchPullRequest[]; gitHubPullRequests: PaletteGitHubPullRequest[]; docs: PaletteSearchDoc[]; /** Whether the server did not answer this query yet. */ isPending: boolean; /** Whether the search for this query failed. */ hasFailed: boolean };

const NO_RESULTS: PaletteSearchResults = { threads: [], repositories: [], pullRequests: [] };

/**
 * Server search for the palette. Results of the previous query stay until the
 * next answer arrives; they clear when the palette closes or the query is too
 * short. An answer to an older query, or one that lands after close, is dropped.
 * While the server is still reading GitHub for a pull request number, the hook asks again.
 */
export function usePaletteSearch(query: string, isOpen: boolean): Results {
    const [results, setResults] = useState<PaletteSearchResults>(NO_RESULTS);
    const [answered, setAnswered] = useState<string | null>(null);
    const [hasFailed, setHasFailed] = useState(false);
    const guard = useRef<ReturnType<typeof latestOnly<PaletteSearchResults>> | null>(null);
    guard.current ??= latestOnly<PaletteSearchResults>();
    const trimmed = query.trim();
    const isSearching = isOpen && trimmed.length >= MINIMUM_CHARACTERS && trimmed.length <= MAXIMUM_CHARACTERS;

    useEffect(() => {
        if (!isSearching) {
            setResults(NO_RESULTS);
            setAnswered(null);
            setHasFailed(false);

            return;
        }

        const controller = new AbortController();
        let timer: ReturnType<typeof setTimeout>;
        const fetchResults = (polls: number) => {
            (guard.current as NonNullable<typeof guard.current>)(fetchJsonWithRetry<PaletteSearchResults>(search.url({ query: { query: trimmed } }), { signal: controller.signal }))
                .then((body) => {
                    if (body === null || controller.signal.aborted) {
                        return;
                    }
                    setResults(body);
                    setAnswered(trimmed);
                    setHasFailed(false);
                    if (body.gitHubPullRequests?.state === 'loading' && polls < GITHUB_POLL_LIMIT) {
                        timer = setTimeout(() => fetchResults(polls + 1), GITHUB_POLL_MILLISECONDS);
                    }
                })
                .catch(() => {
                    if (!controller.signal.aborted) {
                        setResults(NO_RESULTS);
                        setAnswered(trimmed);
                        setHasFailed(true);
                    }
                });
        };
        timer = setTimeout(() => fetchResults(0), DEBOUNCE_MILLISECONDS);

        return () => {
            clearTimeout(timer);
            controller.abort();
        };
    }, [isSearching, trimmed]);

    return { ...results, gitHubPullRequests: results.gitHubPullRequests?.pullRequests ?? [], docs: results.docs ?? [], isPending: isSearching && answered !== trimmed && navigator.onLine, hasFailed: isSearching && hasFailed && answered === trimmed };
}
