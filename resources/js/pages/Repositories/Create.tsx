import { Head, Link, useForm, usePage } from '@inertiajs/react';
import { Button, Checkbox, EmptyState, Field, PageHeader, Select, Skeleton, TextInput, cn } from '@geocodio/console-ui';
import { AlertTriangle, CircleCheck, Search } from 'lucide-react';
import { useEffect, useMemo, useRef, useState, type ReactNode } from 'react';
import { AddRepositoryRow, ROW_GRID, type RowChoice } from '@/components/repositories/add/AddRepositoryRow';
import { GitHubAccountsCard } from '@/components/repositories/add/GitHubAccountsCard';
import { isWaitingOn } from '@/components/async/asyncState';
import { useLiveProps } from '@/components/async/useLiveProps';
import { RepositoryAccessCard } from '@/components/repositoryAccess/RepositoryAccessCard';
import { AppLayout } from '@/layouts/AppLayout';
import { SETTINGS_COLUMN, settingsCrumbs } from '@/layouts/SettingsLayout';
import { MAX_BATCH_SIZE, addButtonLabel, filterCounts, filterRepositories, selectionSummary, toggleAll, type RepositoryFilter } from '@/lib/addRepositories';
import { guessSentryProject } from '@/lib/sentryProjectGuess';
import { unclaimedErrors } from '@/lib/unclaimedErrors';
import type { AccessView } from '@/repositoryAccess/accessView';
import { useRepositoryAccess } from '@/repositoryAccess/useRepositoryAccess';
import { health } from '@/routes';
import repos from '@/routes/repos';
import type { Fetched } from '@/types/async';
import type { PageProps } from '@/types/shared';
import type { AddableCatalog, AddableRepository, RepositoryDocsLinks, SentryProjectOption, RepositoryOptions } from '@/types/repositories';
import { useContentEntrance } from '@/lib/useContentEntrance';

type Props = PageProps<{
    options: RepositoryOptions;
    docsLinks: RepositoryDocsLinks;
    currentUserId: string;
    installationUrl: string | null;
    added: string[];
    catalog: AddableCatalog;
    sentryProjects: Fetched<SentryProjectOption[]>;
    /** The repository a thread's Connect link names (preselected once the list loads) and that thread, where saving returns to. */
    prefill: { repo: string | null; thread: string | null };
}>;

type BulkItem = {
    selected_github_repo: string;
    selected_github_repo_id: number | null;
    name: string;
    description: string;
    default_branch: string;
    ci_system: string;
    sentry_projects: string[];
    pr_review_enabled: boolean;
};

type BulkPayload = { thread: string | null; repositories: BulkItem[]; apply_to_open_prs: boolean; default_responsible_user_id: string | null };

const FILTERS: { key: RepositoryFilter; label: string }[] = [
    { key: 'active', label: 'Active' },
    { key: 'all', label: 'All' },
    { key: 'selected', label: 'Selected' },
];

function SkeletonRows() {
    return (
        <ul className="divide-y divide-hair" data-testid="catalog-loading" aria-busy="true">
            {Array.from({ length: 6 }, (_, index) => (
                <li key={index} className="flex items-center gap-3 px-4 py-3.5">
                    <Skeleton className="size-4" />
                    <div className="flex flex-1 flex-col gap-1.5">
                        <Skeleton className="h-3.5 w-40" />
                        <Skeleton className="h-3 w-2/3" />
                    </div>
                </li>
            ))}
        </ul>
    );
}

const DETECT_POLL_MS = 1500;
const DETECT_MAX_TRIES = 20;

/** The CI system is read from GitHub in the background: the endpoint answers `loading` until it is `ready`, so ask again. */
async function detectCiSystem(fullName: string, signal: AbortSignal): Promise<{ ciSystem: string }> {
    for (let attempt = 1; attempt <= DETECT_MAX_TRIES; attempt++) {
        const response = await fetch(repos.githubDetect.url({ query: { full_name: fullName } }), { headers: { Accept: 'application/json' }, signal });
        const data = (await response.json()) as { ciSystem: string; state: 'loading' | 'ready' };

        if (data.state === 'ready') {
            return data;
        }

        await new Promise((resolve) => setTimeout(resolve, DETECT_POLL_MS));
    }

    return { ciSystem: 'none' };
}

export default function Create({ options, currentUserId, installationUrl, added, catalog, sentryProjects, prefill }: Props) {
    const { auth } = usePage<PageProps>().props;
    const userId = auth.user?.id;
    const isYakAdmin = auth.user?.isAdmin === true;
    const { view: connectView } = useRepositoryAccess(true, ['catalog']);
    const connect: AccessView | null = connectView ?? (catalog.connect === 'reconnect' ? { kind: 'reconnect' } : null);
    const sentryOptions = sentryProjects.data ?? [];

    useLiveProps({ channel: userId === undefined ? null : `user.${userId}`, props: ['catalog', 'sentryProjects'], isWaiting: isWaitingOn([sentryProjects]) || catalog.state === 'loading' || catalog.state === 'refreshing' });

    const entrance = useContentEntrance(catalog.state === 'loading');
    const [choices, setChoices] = useState<Record<string, RowChoice>>({});
    const [filter, setFilter] = useState<RepositoryFilter>('active');
    const [search, setSearch] = useState('');
    const [applyToOpenPrs, setApplyToOpenPrs] = useState(true);
    const [responsibleUserId, setResponsibleUserId] = useState(currentUserId);
    const submittedOrder = useRef<string[]>([]);
    const now = useMemo(() => Date.now(), []);
    const form = useForm<BulkPayload>({ thread: prefill.thread, repositories: [], apply_to_open_prs: true, default_responsible_user_id: null });

    const repositories = catalog.repositories;
    const selected = useMemo(() => new Set(Object.keys(choices)), [choices]);
    const shown = filterRepositories(repositories, filter, search, selected, now);
    const counts = filterCounts(repositories, search, selected, now);
    const selectedRepositories = repositories.filter((repository) => selected.has(repository.fullName));
    const reviewOnCount = selectedRepositories.filter((repository) => choices[repository.fullName]?.review).length;
    const isAllShownSelected = shown.length > 0 && shown.every((repository) => selected.has(repository.fullName));

    // A partly failed batch created some repositories: they leave the selection, and the list no longer offers them.
    const addedKey = added.join('\n');

    useEffect(() => {
        if (added.length > 0) {
            setChoices((current) => Object.fromEntries(Object.entries(current).filter(([fullName]) => !added.includes(fullName))));
        }
    // oxlint-disable-next-line react-hooks/exhaustive-deps -- keyed on the joined names, the array is new every render
    }, [addedKey]);

    const rowErrors = useMemo(() => {
        const byRepository: Record<string, string[]> = {};

        for (const [key, message] of Object.entries(form.errors)) {
            const match = /^repositories\.(\d+)\./.exec(key);
            const fullName = match ? submittedOrder.current[Number(match[1])] : undefined;

            if (fullName !== undefined) {
                (byRepository[fullName] ??= []).push(message);
            }
        }

        return byRepository;
    }, [form.errors]);
    const generalErrors = unclaimedErrors(form.errors as Record<string, string>, ['repositories']).concat(
        Object.entries(form.errors).filter(([key]) => key === 'repositories').map(([, message]) => message),
    ).concat(
        // A row that the reloaded list no longer offers (it is on Yak now) has no place to show its error.
        catalog.state === 'loading' ? [] : Object.entries(rowErrors).filter(([fullName]) => !repositories.some((repository) => repository.fullName === fullName)).flatMap(([fullName, messages]) => messages.map((message) => `${fullName}: ${message}`)),
    );

    const emptyCopy =
        repositories.length === 0
            ? catalog.onYakCount > 0
                ? { title: 'Yours are all on Yak', body: 'Miss one? Give the Yak app access to it on GitHub, below.' }
                : { title: 'No repository of yours to add', body: isYakAdmin ? 'The Yak app reaches no repository that you can open on GitHub. Give it access below.' : 'You can add a repository when you are one of its admins on GitHub and the Yak app may reach it. Ask an admin of the repository, or give the app access below.' }
            : filter === 'selected'
              ? { title: 'Nothing selected yet', body: 'Tick a repository to see it here.' }
              : search.trim() !== ''
                ? { title: `No repositories match “${search.trim()}”`, body: 'Try another name, or switch to All.' }
                : { title: 'No active repositories to add', body: 'Switch to All to see archived and quiet repositories.' };

    // Detection of the CI system runs three at a time, so selecting every row does not flood the server.
    const detectionQueue = useRef<string[]>([]);
    const activeDetections = useRef(0);
    const detectionControllers = useRef(new Set<AbortController>());

    const runDetections = () => {
        while (activeDetections.current < 3 && detectionQueue.current.length > 0) {
            const fullName = detectionQueue.current.shift() as string;

            activeDetections.current++;

            const controller = new AbortController();
            detectionControllers.current.add(controller);

            detectCiSystem(fullName, controller.signal)
                .then((data) => change(fullName, (choice) => (choice.isDetectingCi ? { ciSystem: data.ciSystem, isDetectingCi: false } : {})))
                .catch((error: unknown) => (change(fullName, (choice) => (choice.isDetectingCi ? { ciSystem: error instanceof DOMException && error.name === 'AbortError' ? '' : 'none', isDetectingCi: false } : {}))))
                .finally(() => {
                    detectionControllers.current.delete(controller);
                    activeDetections.current--;
                    runDetections();
                });
        }
    };

    /** Selects the given rows in one step, so each Sentry guess sees the projects the earlier rows of the same step took. */
    const selectMany = (requested: AddableRepository[]) => {
        const toSelect = requested.filter((repository) => !selected.has(repository.fullName)).slice(0, Math.max(0, MAX_BATCH_SIZE - selected.size));

        setChoices((current) => {
            const next = { ...current };
            const taken = new Set(Object.values(next).flatMap((choice) => choice.sentryProjects));

            for (const repository of toSelect) {
                if (next[repository.fullName] !== undefined) {
                    continue;
                }

                const guess = guessSentryProject(repository.name, sentryOptions.map((project) => (taken.has(project.value) ? { ...project, linkedTo: 'this batch' } : project)));

                if (guess !== null) {
                    taken.add(guess);
                }

                next[repository.fullName] = { review: true, name: repository.name, description: repository.description ?? '', defaultBranch: repository.defaultBranch, ciSystem: '', isDetectingCi: true, sentryProjects: guess === null ? [] : [guess], isExpanded: false };
            }

            return next;
        });

        detectionQueue.current.push(...toSelect.map((repository) => repository.fullName));
        runDetections();
    };

    // The repository named in the link comes preselected once the list is ready (and the Sentry guess can see its projects).
    const isPrefilled = useRef(false);

    useEffect(() => {
        const linked = prefill.repo === null ? undefined : repositories.find((repository) => repository.fullName.toLowerCase() === prefill.repo?.toLowerCase());

        if (isPrefilled.current || linked === undefined || sentryProjects.state === 'loading') {
            return;
        }

        isPrefilled.current = true;
        selectMany([linked]);
    // oxlint-disable-next-line react-hooks/exhaustive-deps -- prefills once when the list is ready; selectMany is new every render
    }, [repositories, sentryProjects.state]);

    const change = (fullName: string, patch: Partial<RowChoice> | ((choice: RowChoice) => Partial<RowChoice>)) =>
        setChoices((current) => (current[fullName] === undefined ? current : { ...current, [fullName]: { ...current[fullName], ...(typeof patch === 'function' ? patch(current[fullName]) : patch) } }));

    /** A row deselected while it waits in the queue costs no GitHub call. */
    const dropFromDetectionQueue = (isDropped: (fullName: string) => boolean) => {
        detectionQueue.current = detectionQueue.current.filter((fullName) => !isDropped(fullName));
    };

    const toggle = (repository: AddableRepository) => {
        if (selected.has(repository.fullName)) {
            dropFromDetectionQueue((fullName) => fullName === repository.fullName);
            setChoices((current) => Object.fromEntries(Object.entries(current).filter(([fullName]) => fullName !== repository.fullName)));
        } else {
            selectMany([repository]);
        }
    };

    const toggleEveryShown = () => {
        const next = toggleAll(selected, shown);

        dropFromDetectionQueue((fullName) => !next.has(fullName) && shown.some((repository) => repository.fullName === fullName));

        selectMany(shown.filter((repository) => next.has(repository.fullName)));
        setChoices((current) => Object.fromEntries(Object.entries(current).filter(([fullName]) => next.has(fullName) || !shown.some((repository) => repository.fullName === fullName))));
    };

    const submit = () => {
        // A detection that lands between the post and its redirect would use up the flashed result; the finishing job detects the blank ones.
        detectionQueue.current = [];
        detectionControllers.current.forEach((controller) => controller.abort());

        submittedOrder.current = selectedRepositories.map((repository) => repository.fullName);

        form.transform((): BulkPayload => ({
            repositories: selectedRepositories.map((repository) => {
                const choice = choices[repository.fullName];

                return {
                    selected_github_repo: repository.fullName,
                    selected_github_repo_id: repository.id,
                    name: choice.name,
                    description: choice.description,
                    default_branch: choice.defaultBranch,
                    ci_system: choice.ciSystem,
                    sentry_projects: choice.sentryProjects,
                    pr_review_enabled: choice.review,
                };
            }),
            thread: prefill.thread,
            apply_to_open_prs: applyToOpenPrs,
            default_responsible_user_id: responsibleUserId === '' ? null : responsibleUserId,
        }));
        form.post(repos.bulkStore.url(), {
            preserveScroll: true,
            // A repository the search or filter hides would keep its error out of sight, so the list shows every selected row.
            onError: (errors) => {
                if (Object.keys(errors).some((key) => key.startsWith('repositories.'))) {
                    setSearch('');
                    setFilter('selected');
                }
            },
        });
    };

    return (
        <>
            <Head title="Add repositories" />
            <PageHeader crumbs={settingsCrumbs('repositories', 'Add')} />
            {connect !== null ? <div className="min-h-0 flex-1 overflow-auto px-4 py-12 sm:py-16"><RepositoryAccessCard view={connect} /></div> : (
            <div className="relative flex min-h-0 flex-1 flex-col">
                <div className="min-h-0 flex-1 overflow-auto">
                    <div className={cn(SETTINGS_COLUMN, 'py-6')}>
                        <h1 className="mb-1 text-[18px] font-semibold">Add repositories</h1>
                        <p className="mb-5 text-[13px] text-muted" data-testid="not-on-yak-count">
                            {catalog.state === 'loading' || catalog.error ? '\u00a0' : `${isYakAdmin ? 'Every repository that you can open on GitHub' : 'The repositories that you administer on GitHub'}. ${repositories.length === 0 ? 'None is left to add' : `${repositories.length} ${repositories.length === 1 ? 'is' : 'are'} not on Yak yet`}.`}
                        </p>
                        {added.length > 0 && (
                            <div className="mb-4 flex flex-wrap items-center justify-between gap-2 rounded-card border border-hair bg-ok/10 px-4 py-3 text-[13px]" role="status" data-testid="added-banner">
                                <span className="inline-flex items-center gap-2"><CircleCheck size={15} className="text-ok" aria-hidden />{added.length} added. The ones below could not be added.</span>
                                <Link href={repos.adding.url({ query: { ids: added } })} className="text-accent-text hover:underline">View setup</Link>
                            </div>
                        )}

                        {generalErrors.length > 0 && (
                            <div className="mb-4 rounded-card border border-hair bg-panel-2 p-4 text-[13px] text-fail" role="alert" data-testid="repository-form-errors">
                                <p className="mb-1 font-medium">The repositories could not be added.</p>
                                <ul className="list-disc pl-5">
                                    {generalErrors.map((message) => (
                                        <li key={message}>{message}</li>
                                    ))}
                                </ul>
                            </div>
                        )}

                        <div className="grid grid-cols-1 gap-6 lg:grid-cols-[minmax(0,1fr)_300px]">
                            <section className="min-w-0 rounded-card border border-hair bg-panel" aria-label="Repositories that are not on Yak">
                                <div className="flex flex-wrap items-center gap-3 border-b border-hair px-4 py-3">
                                    <div className="relative min-w-[200px] flex-1">
                                        <TextInput aria-label="Search repositories" placeholder="Search by name or description" className="w-full pl-8" value={search} onChange={(event) => setSearch(event.target.value)} data-testid="repository-search" />
                                        <Search size={14} className="pointer-events-none absolute top-1/2 left-2.5 -translate-y-1/2 text-faint" aria-hidden />
                                    </div>
                                    <div className="flex gap-1" role="group" aria-label="Filter">
                                        {FILTERS.map(({ key, label }) => (
                                            <button key={key} type="button" aria-pressed={filter === key} onClick={() => setFilter(key)} className={`rounded-pill px-3 py-1 text-[12px] ${filter === key ? 'bg-accent-soft font-medium text-accent-text' : 'text-muted hover:bg-panel-2'}`} data-testid={`filter-${key}`}>
                                                {label}{catalog.state === 'loading' ? '' : ` ${counts[key]}`}
                                            </button>
                                        ))}
                                    </div>
                                </div>

                                {catalog.state === 'loading' ? (
                                    <SkeletonRows />
                                ) : (
                                    catalog.error ? (
                                        <div className={cn('m-4 flex items-start gap-2 rounded-lg bg-fail/10 px-3 py-3 text-[13px]', entrance)} role="alert" data-testid="catalog-error">
                                            <AlertTriangle size={15} className="mt-0.5 shrink-0 text-fail" aria-hidden />
                                            <p>
                                                {catalog.error}{' '}
                                                <Link href={health.url()} className="text-accent-text underline">Open the health page</Link>
                                            </p>
                                        </div>
                                    ) : (
                                        <div className={entrance}>
                                            <div className={`${ROW_GRID} border-b border-hair px-4 py-2 text-[11px] font-medium tracking-wide text-muted uppercase`}>
                                                <Checkbox label="Select all shown" hideLabel checked={isAllShownSelected ? true : shown.some((repository) => selected.has(repository.fullName)) ? 'indeterminate' : false} onCheckedChange={toggleEveryShown} />
                                                <span>Repository</span>
                                                <span className="hidden sm:block">Last push</span>
                                                <span className="hidden sm:block">CI</span>
                                                <span className="hidden sm:block">Review PRs</span>
                                                <span />
                                            </div>
                                            {shown.length === 0 ? (
                                                <EmptyState {...emptyCopy} />
                                            ) : (
                                                <ul className="divide-y divide-hair" data-testid="catalog-rows">
                                                    {shown.map((repository) => (
                                                        <AddRepositoryRow
                                                            key={repository.fullName}
                                                            repository={repository}
                                                            choice={choices[repository.fullName]}
                                                            errors={rowErrors[repository.fullName] ?? []}
                                                            options={options}
                                                            sentryProjects={sentryOptions}
                                                            guessedSentryProject={null}
                                                            canLinkSentry={isYakAdmin}
                                                            now={now}
                                                            onToggle={() => toggle(repository)}
                                                            onChange={(patch) => change(repository.fullName, patch)}
                                                        />
                                                    ))}
                                                </ul>
                                            )}
                                        </div>
                                    )
                                )}

                                <p className="flex items-center justify-between gap-3 border-t border-hair px-4 py-3 text-[12px] text-muted">
                                    <span>{catalog.state !== 'loading' && !catalog.error ? `${catalog.onYakCount} of yours already on Yak` : ''}</span>
                                    <a href={installationUrl ?? 'https://github.com/settings/apps'} target="_blank" rel="noopener noreferrer" className="text-accent-text underline">Give the Yak app access to more</a>
                                </p>
                           </section>

                            <aside className="flex flex-col gap-4 lg:sticky lg:top-0 lg:self-start" aria-label="GitHub accounts and settings for every repository">
                                {(catalog.state === 'loading' || catalog.accounts.length > 0) && <GitHubAccountsCard catalog={catalog} />}
                                <div className="rounded-card border border-hair bg-panel p-4">
                                    <h2 className="mb-3 text-[13px] font-semibold">For every repository you add</h2>
                                    <div className="flex flex-col gap-4">
                                        <Checkbox label="Review the pull requests that are open now" checked={applyToOpenPrs} onCheckedChange={setApplyToOpenPrs} />
                                        <Field label="Responsible person">
                                            <Select options={[...options.users, { value: '', label: 'Nobody' }]} value={responsibleUserId} onChange={(value) => setResponsibleUserId(value ?? '')} />
                                        </Field>
                                    </div>
                                </div>
                            </aside>
                        </div>
                    </div>
                </div>

                <div className="sticky bottom-0 z-10 border-t border-hair bg-panel/95 px-4 py-3 sm:px-8 backdrop-blur" data-testid="add-bar">
                    <div className="mx-auto flex w-full max-w-[1136px] flex-wrap items-center justify-between gap-3">
                        <p className="text-[13px] text-muted" data-testid="selection-summary">{selectedRepositories.length === 0 ? 'No repositories selected' : selectionSummary(selectedRepositories.length, reviewOnCount)}</p>
                        <div className="flex items-center gap-2">
                            <Button variant="tertiary" disabled={selectedRepositories.length === 0 || form.processing} onClick={() => setChoices({})}>Clear selection</Button>
                            <Button variant="primary" disabled={selectedRepositories.length === 0} pending={form.processing} onClick={submit} data-testid="save-repository">
                                {selectedRepositories.length === 0 ? 'Add repositories' : addButtonLabel(selectedRepositories.length)}
                            </Button>
                        </div>
                    </div>
                </div>
            </div>
            )}
        </>
    );
}

Create.layout = (page: ReactNode) => <AppLayout>{page}</AppLayout>;
