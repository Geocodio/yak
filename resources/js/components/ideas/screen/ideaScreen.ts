import type { IdeaBuild, SharedFile, ThreadMessage } from '../../../types/threads.ts';
import { plainText } from '../../threads/conversation/foldConversation.ts';

/** The texts that a ticket and a build start from: one for each build; the same names as in `IdeaPages`. */
const REQUEST = 'build.md';
const REQUESTS = /^build(?:-([a-z0-9-]+))?\.md$/;
const SUMMARY = 'where-are-we.html';

const FIXED_NAMES: Record<string, string> = { [REQUEST]: 'The request', [SUMMARY]: 'Where we are' };

/** What a person calls a shared file: the page's own title, else its file name in words. */
export function pageName(file: Pick<SharedFile, 'name' | 'page'>): string {
    const build = REQUESTS.exec(file.name)?.[1];

    if (build !== undefined) {
        return `The request: ${build.replaceAll('-', ' ')}`;
    }

    const words = file.name.replace(/\.[a-z0-9]+$/i, '').replace(/[-_\s]+/g, ' ').trim();

    return FIXED_NAMES[file.name] ?? file.page?.title ?? (words === '' ? file.name : words.charAt(0).toUpperCase() + words.slice(1));
}

export const isSummary = (file: SharedFile): boolean => file.name === SUMMARY;

/** The requests that can be read, the newest file of each name: one for each build. */
export function requestsOf(files: SharedFile[]): SharedFile[] {
    const requests = files.filter((file) => REQUESTS.test(file.name) && file.page?.isGone !== true);

    return requests.filter((file, index) => !requests.slice(index + 1).some(({ name }) => name === file.name));
}

/** The requests that no build works on or has finished. One whose build closed without a merge counts again. */
export function unbuiltRequests(requests: SharedFile[], builds: Pick<IdeaBuild, 'request' | 'isOver'>[]): SharedFile[] {
    return requests.filter(({ name }) => !builds.some((build) => build.request === name && !build.isOver));
}

/** The shared files that a request names by their exact names, which go along with the build. */
export function filesNamedIn(text: string, files: SharedFile[]): SharedFile[] {
    const isNamed = (name: string): boolean => new RegExp(`(?<![\\w./-])${name.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')}(?![\\w-]|\\.\\w)`).test(text);

    return files.filter((file, index) => !REQUESTS.test(file.name) && isNamed(file.name) && !files.slice(index + 1).some(({ name }) => name === file.name));
}

/** "Everything so far": the summary first, then every file in the order it was made, so nothing moves when a page changes. */
export function rowFiles(files: SharedFile[]): SharedFile[] {
    return [...files.filter(isSummary), ...files.filter((file) => !isSummary(file))];
}

/** "6 decided, 2 open", or how many versions there are. */
export function pageDetail(file: SharedFile, version: number): string {
    if (file.page?.isGone === true) {
        return 'The file is gone';
    }

    const parts = file.page?.parts ?? null;

    return parts !== null ? `${parts.decided.length} decided, ${parts.open.length} open` : `${version} ${version === 1 ? 'version' : 'versions'}`;
}

const MOST_SUGGESTIONS = 3;
const LONGEST_SUGGESTION = 120;
/** The list that `IdeaRules` asks for at the end of a reply: "Next:" on its own line, and nothing after the list. */
const SUGGESTIONS = /<p>(?:<strong>)?Next(?: I could)?:?(?:<\/strong>)?:?<\/p>\s*<(ul|ol)[^>]*>((?:(?!<\/?(?:ul|ol)\b)[\s\S])*)<\/\1>\s*$/i;

/** What a reply offers to do next, and the reply without that list. A reply that ends in another way offers nothing and stays whole. */
export function suggestionsOf(html: string): { suggestions: string[]; rest: string } {
    const match = SUGGESTIONS.exec(html);
    const suggestions = [...(match?.[2] ?? '').matchAll(/<li>([\s\S]*?)<\/li>/g)].map(([, item]) => plainText(item)).filter((text) => text !== '');

    return match === null || suggestions.length === 0 || suggestions.length > MOST_SUGGESTIONS || suggestions.some((text) => text.length > LONGEST_SUGGESTION)
        ? { suggestions: [], rest: html }
        : { suggestions, rest: html.slice(0, match.index) };
}

/** The slug of the first repository of the list that the text names by its whole name, on GitHub or in Yak. */
export function repositoryIn(text: string, repositories: { slug: string; fullName: string }[]): string | undefined {
    const lowered = text.toLowerCase();
    const placeOf = (repository: string): number => {
        const escaped = repository.toLowerCase().replace(/[.*+?^${}()|[\]\\]/g, '\\$&');

        return lowered.search(new RegExp(`(?<![\\w./-])(?:(?:https?://)?github\\.com/)?${escaped}(?![\\w-]|\\.\\w)`));
    };

    return repositories
        .flatMap(({ slug, fullName }) => [fullName, slug].map((name) => ({ slug, place: placeOf(name) })))
        .filter(({ place }) => place !== -1)
        .sort((first, second) => first.place - second.place)[0]?.slug;
}

const WRITE = 'Write the full request of this idea';
export const WRITE_REQUEST = `${WRITE} as the shared file build.md. When it needs more than one build, write one build-<name>.md for each.`;
export const writeAgain = (file: Pick<SharedFile, 'name'>): string => `${WRITE} again as the shared file ${file.name}, with everything that changed since.`;

/**
 * How far the text is, read from the conversation: a request for it that is newer than the file is being worked on
 * while Yak works, and brought nothing once Yak stopped.
 */
export function requestState({ file, messages, isWorking, unsent }: { file: SharedFile | null; messages: Pick<ThreadMessage, 'text' | 'sentAt' | 'state'>[]; isWorking: boolean; unsent: { text: string; status: string }[] }): { state: 'none' | 'unsent' | 'writing' | 'nothing' | 'ready'; since: string | null } {
    const isAsk = ({ text }: { text: string }): boolean => text === (file === null ? WRITE_REQUEST : writeAgain(file)) || (file !== null && text === WRITE_REQUEST);
    const waiting = unsent.filter(isAsk).at(-1);

    if (waiting !== undefined) {
        return { state: waiting.status === 'refused' ? 'unsent' : 'writing', since: null };
    }

    const asked = messages.filter((message) => isAsk(message) && message.state !== 'cancelled').at(-1);
    const savedAt = file === null ? null : (file.versions.at(-1)?.createdAt ?? file.createdAt);

    if (asked !== undefined && (savedAt === null || Date.parse(savedAt) < Date.parse(asked.sentAt)) && (isWorking || asked.state === 'pending')) {
        return { state: 'writing', since: asked.sentAt };
    }

    return { state: file !== null ? 'ready' : asked !== undefined ? 'nothing' : 'none', since: null };
}
