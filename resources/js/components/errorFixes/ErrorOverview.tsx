import { Skeleton } from '@geocodio/console-ui';
import type { ReactNode } from 'react';
import { FilterLine } from '@/components/observations/FilterLine';
import { ThreadStateIcon } from '@/components/shell/ThreadStateIcon';
import { sourceIcon } from '@/components/threads/threadMarks';
import { filterField } from '@/components/viewMenu/menuSpec';
import { ViewMenu } from '@/components/viewMenu/ViewMenu';
import { useDocsUrl } from '@/lib/docsUrl';
import type { ErrorFixesData, ErrorKind } from '@/types/errorFixes';
import type { ViewerState } from '@/types/shell';
import { NO_ERROR_FILTERS, SECTIONS, countErrors, reposOf, unclaimed, type ErrorFilters } from './errorFixes';

type Section = NonNullable<ErrorFilters['section']>;

const SECTION_LINES: { key: Section; title: string }[] = [...SECTIONS, { key: 'nothing', title: 'Nothing to merge' }];

/** The mark that most rows of the section wear. */
const SECTION_STATES: Record<Section, ViewerState> = { asks: 'needs_you', look: 'your_turn', ready: 'review_for_you', working: 'working', done: 'merged', nothing: 'closed' };

const KIND_LINES: { key: ErrorKind; title: string; source: string }[] = [
    { key: 'alert', title: 'Sentry errors', source: 'sentry' },
    { key: 'check', title: 'Failed checks', source: 'github' },
    { key: 'preview', title: 'Broken previews', source: 'preview_repair' },
];

function Lines({ title, testId, children }: { title: string; testId: string; children: ReactNode }) {
    return (
        <section className="mt-6 @max-4xl:hidden" data-testid={testId}>
            <h3 className="mb-1 text-[12.5px] font-semibold">{title}</h3>
            {children}
        </section>
    );
}

/** What waits for an owner, in words: "2 ask a question. 1 needs a look. 1 has a fix to review." */
function waitingWords(rows: ReturnType<typeof unclaimed>): string {
    const count = (section: Section) => rows.filter((row) => row.section === section).length;
    const [asks, look, ready] = [count('asks'), count('look'), count('ready')];

    return [
        ...(asks > 0 ? [`${asks} ${asks === 1 ? 'asks' : 'ask'} a question.`] : []),
        ...(look > 0 ? [`${look} ${look === 1 ? 'needs' : 'need'} a look.`] : []),
        ...(ready > 0 ? [`${ready} ${ready === 1 ? 'has' : 'have'} a fix to review.`] : []),
    ].join(' ');
}

/**
 * The column beside the open errors: how many wait for an owner, and what to narrow the list to. A second click takes a
 * pick away again. A narrow page has one menu for it above the list. `errors` is undefined while they load, and null when there are none to show.
 */
export function ErrorOverview({ errors, filters, onFilter, repoName }: { errors: ErrorFixesData | null | undefined; filters: ErrorFilters; onFilter: (next: Partial<ErrorFilters>) => void; repoName: (slug: string) => string }) {
    const docs = useDocsUrl('threads/#errors-yak-works-on');

    return (
        <>
            {errors === undefined ? <Loading /> : errors === null ? null : <Filters errors={errors} filters={filters} onFilter={onFilter} repoName={repoName} />}
            <p className="mt-6 text-[12.5px]/[18px] text-muted first:mt-0 @max-4xl:mt-2" data-testid="errors-about">
                Sentry errors, failed checks and broken previews, for the whole team.{' '}
                <a href={docs} target="_blank" rel="noreferrer" className="text-accent-text underline underline-offset-2">How observations work</a>
            </p>
        </>
    );
}

function Loading() {
    return (
        <div className="flex flex-col gap-3 @max-4xl:hidden" aria-hidden>
            {['w-[60%]', 'w-full', 'w-full', 'w-full', 'w-full'].map((width, index) => <Skeleton key={index} className={`h-4 ${width}`} />)}
        </div>
    );
}

function Filters({ errors, filters, onFilter, repoName }: { errors: ErrorFixesData; filters: ErrorFilters; onFilter: (next: Partial<ErrorFilters>) => void; repoName: (slug: string) => string }) {
    const waiting = unclaimed(errors.rows);
    const words = waitingWords(waiting);
    const repos = reposOf(errors);
    const count = (next: Partial<ErrorFilters>) => countErrors(errors, { ...filters, ...next });
    const sections = SECTION_LINES.map((line) => ({ ...line, count: count({ section: line.key }) }));
    const kinds = KIND_LINES.filter(({ key }) => errors.rows.some((row) => row.errorKind === key) || errors.quiet.some(({ kind }) => kind === key)).map((line) => ({ ...line, count: count({ kind: line.key }) }));
    const repoLines = repos.map((repo) => ({ repo, count: count({ repo }) }));
    const single = (value: string | null) => (value === null ? [] : [value]);
    const names = [
        ...sections.filter(({ key }) => key === filters.section).map(({ title }) => title),
        ...single(filters.repo).map(repoName),
        ...kinds.filter(({ key }) => key === filters.kind).map(({ title }) => title),
    ];
    const menu = [{
        key: 'fields',
        entries: [
            filterField({ key: 'section', label: 'Where they stand', isSingle: true, options: sections.map(({ key, title, count: number }) => ({ key, label: title, count: number })), picked: single(filters.section), onChange: ([section]) => onFilter({ section: (section as Section | undefined) ?? null }) }),
            ...(repos.length > 1 ? [filterField({ key: 'repo', label: 'Repository', isSingle: true, options: repoLines.map(({ repo, count: number }) => ({ key: repo, label: repoName(repo), count: number })), picked: single(filters.repo), onChange: ([repo]) => onFilter({ repo: repo ?? null }) })] : []),
            ...(kinds.length > 1 ? [filterField({ key: 'kind', label: 'What started them', isSingle: true, options: kinds.map(({ key, title, count: number }) => ({ key, label: title, count: number })), picked: single(filters.kind), onChange: ([kind]) => onFilter({ kind: (kind as ErrorKind | undefined) ?? null }) })] : []),
        ],
    }];

    return (
        <>
            <h2 className="text-[15px] font-semibold tracking-tight" data-testid="errors-waiting">{waiting.length === 0 ? 'Nothing waits for an owner' : `${waiting.length} without an owner`}</h2>
            {words === '' ? null : <p className="mt-0.5 text-[13px] text-muted" data-testid="errors-waiting-words">{words}</p>}
            <div className="mt-2 -ml-2 @4xl:hidden">
                <ViewMenu title="Everything" sections={menu} filters={names} onClearFilters={() => onFilter(NO_ERROR_FILTERS)} testId="errors-view" />
            </div>
            <Lines title="Where they stand" testId="errors-sections">
                {sections.map(({ key, title, count: number }) => (
                    <FilterLine key={key} mark={<ThreadStateIcon state={SECTION_STATES[key]} />} label={title} count={number} isPressed={filters.section === key} onClick={() => onFilter({ section: filters.section === key ? null : key })} />
                ))}
            </Lines>
            {repos.length > 1 ? (
                <Lines title="Repositories" testId="errors-repos">
                    <FilterLine label="All" count={count({ repo: null })} isPressed={filters.repo === null} onClick={() => onFilter({ repo: null })} />
                    {repoLines.map(({ repo, count: number }) => (
                        <FilterLine key={repo} label={repoName(repo)} count={number} isPressed={filters.repo === repo} onClick={() => onFilter({ repo: filters.repo === repo ? null : repo })} />
                    ))}
                </Lines>
            ) : null}
            {kinds.length > 1 ? (
                <Lines title="What started them" testId="errors-kinds">
                    {kinds.map(({ key, title, source, count: number }) => (
                        <FilterLine key={key} icon={sourceIcon(source)} label={title} count={number} isPressed={filters.kind === key} onClick={() => onFilter({ kind: filters.kind === key ? null : key })} />
                    ))}
                </Lines>
            ) : null}
        </>
    );
}
