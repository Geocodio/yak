import { Popover } from '@base-ui/react/popover';
import { cn } from '@geocodio/console-ui';
import { Check, ChevronDown, GitBranch, GitPullRequest, Loader2, Search, X } from 'lucide-react';
import { useEffect, useRef, useState, type KeyboardEvent, type ReactNode } from 'react';
import { readRemote } from '@/lib/readRemote';
import { existingWork } from '@/routes/threads';
import { groupOpenWork, pullRequestLine, pullRequestLinksIn, threadBadge, workOfBranch, workOfPullRequest, type PullRequestLink } from '@/threads/existingWork';
import type { OpenPullRequest, OpenWorkList, PickedWork } from '@/types/existing-work';
import type { Fetched } from '@/types/async';
import { CHIP_TAG, CHIP_TRIGGER } from './chipStyles';

const SEARCH_AFTER_MS = 300;

/** What the endpoint answers: the list at the top level, and the state of the job that reads it. */
type WorkAnswer = OpenWorkList & Fetched<OpenWorkList>;

const isUnreachable = (answer: WorkAnswer) => answer.state === 'unreachable' && answer.data === null;
const ROW = 'flex w-full items-center gap-2.5 px-3 py-1.5 text-left text-[13px] leading-[1.4] text-body outline-none hover:bg-panel-2 focus-visible:bg-panel-2 disabled:cursor-not-allowed disabled:text-muted disabled:hover:bg-transparent';

function Row({ title, line, badges, disabled = false, isPicked = false, onPick }: { title: string; line?: string; badges: (string | null)[]; disabled?: boolean; isPicked?: boolean; onPick: () => void }) {
    return (
        <button type="button" disabled={disabled} aria-current={isPicked || undefined} onClick={onPick} className={ROW} data-work-row data-testid="work-row">
            <span className="min-w-0 flex-1">
                <span className="block truncate font-medium" title={title}>{title}</span>
                {line !== undefined && <span className="block truncate text-[12px] text-muted">{line}</span>}
            </span>
            {badges.map((badge) => badge !== null && <span key={badge} className={CHIP_TAG}>{badge}</span>)}
            {isPicked && <Check size={14} className="shrink-0 text-accent-text" aria-hidden="true" />}
        </button>
    );
}

function Group({ title, children }: { title: string; children: ReactNode[] }) {
    return children.length === 0 ? null : (
        <div role="group" aria-label={title}>
            <div className="px-3 pb-1 pt-2.5 text-[11px] font-semibold text-muted" aria-hidden="true">{title}</div>
            {children}
        </div>
    );
}

/**
 * The chip next to the primary repository that says which branch the thread works on. A new branch is the default; the
 * list behind it offers the open pull requests and branches of the repository, so a thread can continue one of them.
 */
export function WorkPicker({ repo, work, findingNumber, disabled, onChange, onLink }: {
    repo: string;
    work: PickedWork | null;
    /** The number of a pasted pull request that is being looked up. */
    findingNumber: number | null;
    disabled: boolean;
    onChange: (work: PickedWork | null) => void;
    /** Picks the pull request of a pasted link, and gives the reason when that is not possible. */
    onLink: (link: PullRequestLink) => Promise<string | null>;
}) {
    const [isOpen, setIsOpen] = useState(false);
    const [query, setQuery] = useState('');
    const [loaded, setLoaded] = useState<{ repo: string; list: OpenWorkList } | null>(null);
    const [found, setFound] = useState<{ query: string; list: OpenWorkList } | null>(null);
    const [hasFailed, setHasFailed] = useState(false);
    const [attempt, setAttempt] = useState(0);
    const [linkProblem, setLinkProblem] = useState<string | null>(null);
    const inputRef = useRef<HTMLInputElement>(null);
    const listRef = useRef<HTMLDivElement>(null);

    const list = loaded?.repo === repo ? loaded.list : null;
    const search = query.trim();
    const isLink = pullRequestLinksIn(query).length > 0;
    // A pasted link skips the search: the pull request is looked up directly.
    const isSearchingGitHub = list?.hasMore === true && search !== '' && !isLink && found?.query !== search && !hasFailed;

    // Every opening asks again: pull requests and threads change while the page stays open.
    useEffect(() => {
        if (!isOpen) {
            return;
        }
        const controller = new AbortController();
        setHasFailed(false);
        readRemote<WorkAnswer>(existingWork.url({ query: { repo, ...(attempt > 0 ? { retry: 1 } : {}) } }), { signal: controller.signal })
            .then((next) => (isUnreachable(next) ? setHasFailed(true) : setLoaded({ repo, list: next })))
            .catch(() => !controller.signal.aborted && setHasFailed(true));

        return () => controller.abort();
    }, [isOpen, repo, attempt]);

    // A large repository does not fit in one answer, so GitHub searches it.
    useEffect(() => {
        if (!isOpen || !isSearchingGitHub) {
            return;
        }
        const controller = new AbortController();
        const number = /^#?(\d{1,9})$/.exec(search)?.[1];
        const timer = window.setTimeout(() => {
            readRemote<WorkAnswer>(existingWork.url({ query: { repo, search, ...(number === undefined ? {} : { number }) } }), { signal: controller.signal })
                .then((next) => (isUnreachable(next) ? setHasFailed(true) : setFound({ query: search, list: next })))
                .catch(() => !controller.signal.aborted && setHasFailed(true));
        }, SEARCH_AFTER_MS);

        return () => {
            window.clearTimeout(timer);
            controller.abort();
        };
    }, [isOpen, isSearchingGitHub, repo, search]);

    const changeOpen = (next: boolean) => {
        setIsOpen(next);
        setQuery('');
        setFound(null);
        setLinkProblem(null);
    };

    const pick = (next: PickedWork | null) => {
        onChange(next);
        changeOpen(false);
    };

    const changeQuery = (value: string) => {
        setQuery(value);
        setLinkProblem(null);
        setHasFailed(false);
        const link = pullRequestLinksIn(value)[0];

        if (link !== undefined) {
            void onLink(link).then((problem) => (problem === null ? changeOpen(false) : setLinkProblem(problem)));
        }
    };

    const rows = (): HTMLButtonElement[] => [...(listRef.current?.querySelectorAll<HTMLButtonElement>('[data-work-row]:not(:disabled)') ?? [])];

    const onKeyDown = (event: KeyboardEvent<HTMLDivElement>) => {
        const isInInput = event.target === inputRef.current;

        if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            event.preventDefault();
            const stops: HTMLElement[] = [...(inputRef.current === null ? [] : [inputRef.current]), ...rows()];
            const next = stops.indexOf(document.activeElement as HTMLElement) + (event.key === 'ArrowDown' ? 1 : -1);
            stops[(next + stops.length) % stops.length]?.focus();
        } else if (event.key === 'Enter' && isInInput) {
            event.preventDefault();
            if (search !== '') {
                rows()[0]?.click();
            }
        }
    };

    const { mine, others, branches } = groupOpenWork((found?.query === search ? found.list : list) ?? { defaultBranch: '', pullRequests: [], branches: [], hasMore: false }, query);
    const isEmpty = mine.length + others.length + branches.length === 0;
    const pullRequestRow = (pullRequest: OpenPullRequest) => (
        <Row
            key={pullRequest.number}
            title={pullRequest.title}
            line={pullRequestLine(pullRequest)}
            badges={[pullRequest.isDraft ? 'Draft' : null, pullRequest.isFork ? 'Fork' : threadBadge(pullRequest.thread)]}
            disabled={pullRequest.isFork}
            isPicked={work?.pullRequest?.number === pullRequest.number}
            onPick={() => pick(workOfPullRequest(pullRequest))}
        />
    );

    return (
        <span className="inline-flex min-w-0 max-w-full items-center gap-0.5">
            <Popover.Root open={isOpen} onOpenChange={changeOpen}>
                <Popover.Trigger disabled={disabled} className={cn(CHIP_TRIGGER, 'min-w-0 pl-[7px]')} data-testid="work-chip">
                    {findingNumber !== null ? (
                        <Loader2 size={13} className="shrink-0 animate-spin text-accent-text motion-reduce:animate-none" aria-hidden="true" />
                    ) : work?.pullRequest ? (
                        <GitPullRequest size={13} className="shrink-0 text-accent-text" aria-hidden="true" />
                    ) : (
                        <GitBranch size={13} className="shrink-0 text-accent-text" aria-hidden="true" />
                    )}
                    <span className="max-w-[250px] truncate">
                        {findingNumber !== null ? `Finding #${findingNumber}` : work === null ? 'New branch' : work.pullRequest === null ? work.branch : `#${work.pullRequest.number} ${work.pullRequest.title}`}
                    </span>
                    <ChevronDown size={13} className="shrink-0 text-faint" aria-hidden="true" />
                </Popover.Trigger>
                <Popover.Portal>
                    <Popover.Positioner align="start" sideOffset={4} collisionPadding={12} className="z-50 outline-none">
                        <Popover.Popup
                            initialFocus={inputRef}
                            aria-label="Branch to work on"
                            onKeyDown={onKeyDown}
                            className="ui-floating flex max-h-[min(440px,var(--available-height))] w-[min(540px,calc(100vw-24px))] flex-col overflow-hidden rounded-card border border-hair bg-panel shadow-overlay outline-none"
                            data-testid="work-picker"
                        >
                            <label className="flex shrink-0 items-center gap-2 border-b border-hair px-3 py-2.5 text-muted">
                                <Search size={14} className="shrink-0" aria-hidden="true" />
                                <input
                                    ref={inputRef}
                                    value={query}
                                    onChange={(event) => changeQuery(event.target.value)}
                                    placeholder="Find by title, number or branch, or paste a link"
                                    aria-label="Find a pull request or branch"
                                    autoComplete="off"
                                    spellCheck={false}
                                    className="min-w-0 flex-1 border-0 bg-transparent text-[13.5px] text-body outline-none placeholder:text-muted max-sm:text-[16px]"
                                    data-testid="work-search"
                                />
                            </label>
                            <div ref={listRef} className="min-h-0 overflow-y-auto overscroll-contain py-1.5" aria-busy={list === null && !hasFailed}>
                                {search === '' && <Row title={list === null ? 'New branch' : `New branch from ${list.defaultBranch}`} badges={[]} isPicked={work === null} onPick={() => pick(null)} />}
                                {!isLink && (
                                    <>
                                        <Group title="Your pull requests">{mine.map(pullRequestRow)}</Group>
                                        <Group title="Other pull requests">{others.map(pullRequestRow)}</Group>
                                        <Group title="Branches without a pull request">
                                            {branches.map((branch) => (
                                                <Row key={branch.name} title={branch.name} badges={[threadBadge(branch.thread)]} isPicked={work !== null && work.pullRequest === null && work.branch === branch.name} onPick={() => pick(workOfBranch(repo, branch))} />
                                            ))}
                                        </Group>
                                    </>
                                )}
                                <div role="status" className="px-3 text-[13px] text-muted empty:hidden" data-testid="work-status">
                                    {linkProblem !== null ? (
                                        <p className="py-2">{linkProblem}</p>
                                    ) : hasFailed ? (
                                        <p className="flex flex-wrap items-center gap-x-2 py-2">
                                            GitHub did not answer.
                                            <button type="button" className="font-medium text-accent-text underline underline-offset-2" onClick={() => setAttempt((current) => current + 1)}>Try again</button>
                                        </p>
                                    ) : isLink || list === null || isSearchingGitHub ? (
                                        <p className="flex items-center gap-2 py-2">
                                            <Loader2 size={13} className="animate-spin motion-reduce:animate-none" aria-hidden="true" />
                                            {isLink ? 'Finding the pull request' : list === null ? 'Loading open pull requests' : 'Searching GitHub'}
                                        </p>
                                    ) : isEmpty ? (
                                        <p className="py-2">{search === '' ? 'No open pull requests or other branches yet.' : 'No open pull request or branch matches.'}</p>
                                    ) : null}
                                </div>
                            </div>
                        </Popover.Popup>
                    </Popover.Positioner>
                </Popover.Portal>
            </Popover.Root>
            {work !== null && (
                <button type="button" disabled={disabled} onClick={() => onChange(null)} aria-label="Go back to a new branch" title="Go back to a new branch" className="inline-grid size-7 shrink-0 place-items-center rounded-lg text-muted hover:bg-panel-2 hover:text-body" data-testid="work-clear">
                    <X size={13} aria-hidden="true" />
                </button>
            )}
        </span>
    );
}
