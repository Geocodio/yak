import { Head, Link, router, usePoll } from '@inertiajs/react';
import { Button, PageHeader, StatusPill } from '@geocodio/console-ui';
import { ArrowUpRight, Plus } from 'lucide-react';
import { useEffect, useState, type ReactNode } from 'react';
import { AppLayout } from '@/layouts/AppLayout';
import { addedTitle, progressSummary } from '@/lib/addRepositories';
import { repos as repositoriesIndex } from '@/routes';
import repos from '@/routes/repos';
import type { PageProps } from '@/types/shared';
import type { SetupProgressRow } from '@/types/repositories';

type Props = PageProps<{ repositories: SetupProgressRow[] }>;

const STATE: Record<SetupProgressRow['state'], { tone: 'ok' | 'info' | 'idle' | 'fail'; label: string; bar: string }> = {
    ready: { tone: 'ok', label: 'Ready', bar: 'bg-ok' },
    running: { tone: 'info', label: 'Setting up', bar: 'bg-accent' },
    waiting: { tone: 'idle', label: 'Waiting', bar: 'bg-faint' },
    failed: { tone: 'fail', label: 'Failed', bar: 'bg-fail' },
};

function ProgressBar({ rows }: { rows: SetupProgressRow[] }) {
    return (
        <div className="flex h-1.5 w-full overflow-hidden rounded-full bg-panel-2" role="presentation" data-testid="setup-progress-bar">
            {(['ready', 'running', 'waiting', 'failed'] as const).map((state) => {
                const count = rows.filter((row) => row.state === state).length;

                return count === 0 ? null : <div key={state} className={STATE[state].bar} style={{ width: `${(count / rows.length) * 100}%` }} />;
            })}
        </div>
    );
}

function ProgressRow({ row }: { row: SetupProgressRow }) {
    const [isRerunning, setIsRerunning] = useState(false);
    const state = STATE[row.state];

    return (
        <li className="flex flex-wrap items-center gap-x-4 gap-y-2 px-4 py-3" data-testid={`setup-row-${row.slug}`}>
            <div className="min-w-0 flex-1 basis-64">
                <p className="truncate text-[13px] font-medium">{row.name}</p>
                <p className={`text-[12px] ${row.state === 'failed' ? 'text-fail' : 'text-muted'} line-clamp-2`}>{row.detail}</p>
            </div>
            <StatusPill tone={state.tone} label={row.state === 'waiting' && row.position !== null ? `Waiting, number ${row.position}` : state.label} pulse={row.state === 'running'} />
            <div className="flex items-center gap-2">
                {row.state === 'failed' && (
                    <Button
                        pending={isRerunning}
                        onClick={() => router.post(repos.rerunSetup.url(row.slug), { stay: true }, { preserveScroll: true, onStart: () => setIsRerunning(true), onFinish: () => setIsRerunning(false) })}
                        data-testid={`rerun-setup-${row.slug}`}
                    >
                        Re-run setup
                    </Button>
                )}
                {row.state === 'ready' || row.setupUrl === null ? (
                    <Link href={row.repositoryUrl} className="inline-flex items-center gap-1 text-[12px] text-accent-text hover:underline">
                        Open repository <ArrowUpRight size={12} aria-hidden />
                    </Link>
                ) : (
                    <Link href={row.setupUrl} className="inline-flex items-center gap-1 text-[12px] text-accent-text hover:underline">
                        Watch the setup <ArrowUpRight size={12} aria-hidden />
                    </Link>
                )}
            </div>
        </li>
    );
}

export default function Adding({ repositories }: Props) {
    const isSettled = repositories.every((row) => row.state === 'ready' || row.state === 'failed');

    // Setup moves on its own; the page follows it until every repository is ready or failed.
    const { start, stop } = usePoll(4000, { only: ['repositories'] }, { autoStart: false, keepAlive: true });

    // A re-run on a settled page makes a repository wait again, and polling follows it from then on.
    useEffect(() => {
        if (isSettled) {
            stop();
        } else {
            start();
        }

        return stop;
    }, [isSettled]);

    return (
        <>
            <Head title="Adding repositories" />
            <PageHeader crumbs={['Repositories', 'Setup']} />
            <div className="min-h-0 flex-1 overflow-auto">
                <div className="mx-auto w-full max-w-[860px] px-6 py-6">
                    <h1 className="mb-1 text-[20px] font-semibold tracking-tight" data-testid="added-title">
                        {addedTitle(repositories.length)}
                    </h1>
                    <p className="mb-5 text-[13px] leading-relaxed text-muted">Yak sets each one up in a sandbox, two at a time. You can leave this page; setup carries on.</p>

                    {repositories.length > 0 && (
                        <div className="mb-4 flex flex-col gap-2" data-testid="setup-summary">
                            <p className="text-[12.5px] text-muted">{progressSummary(repositories)}</p>
                            <ProgressBar rows={repositories} />
                        </div>
                    )}

                    {repositories.length === 0 ? (
                        <p className="rounded-card border border-hair bg-panel-2 p-4 text-[13px] text-muted">These repositories were not found. They may have been removed.</p>
                    ) : (
                        <ul className="divide-y divide-hair rounded-card border border-hair bg-panel">
                            {repositories.map((row) => (
                                <ProgressRow key={row.slug} row={row} />
                            ))}
                        </ul>
                    )}

                    <div className="mt-6 flex items-center justify-end gap-2 border-t border-hair pt-4">
                        <Button onClick={() => router.visit(repositoriesIndex.url())}>Go to repositories</Button>
                        <Button variant="primary" icon={<Plus size={13} />} onClick={() => router.visit(repos.create.url())}>
                            Add more repositories
                        </Button>
                    </div>
                </div>
            </div>
        </>
    );
}

Adding.layout = (page: ReactNode) => <AppLayout>{page}</AppLayout>;
