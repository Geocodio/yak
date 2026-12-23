import { Head, router } from '@inertiajs/react';
import { Badge, Button, PageHeader, StackedTable, StackedTbody, StackedTd, StackedThead, StackedTr, StatusPill, Th, Tr } from '@geocodio/console-ui';
import { Plus, Star } from 'lucide-react';
import { useMemo, type ReactNode } from 'react';
import { useCommandPaletteActions } from '@/commandPalette/useCommandPaletteActions';
import type { PaletteAction } from '@/commandPalette/types';
import { PublicRepoBadge } from '@/components/repositories/PublicRepoBadge';
import { RepositoryAccessCard } from '@/components/repositoryAccess/RepositoryAccessCard';
import { AppLayout } from '@/layouts/AppLayout';
import { clockTime } from '@/lib/format';
import { rowLinkHandlers } from '@/lib/visitRow';
import { useRepositoryAccess } from '@/repositoryAccess/useRepositoryAccess';
import repos from '@/routes/repos';
import type { RepositorySummary } from '@/types/repositories';
import type { PageProps } from '@/types/shared';

type Props = PageProps<{
    repositories: RepositorySummary[];
}>;

const SETUP_TONE: Record<string, 'ok' | 'warn' | 'fail' | 'info' | 'idle'> = {
    ready: 'ok',
    running: 'info',
    pending: 'idle',
    failed: 'fail',
};

function setupTone(status: string): 'ok' | 'warn' | 'fail' | 'info' | 'idle' {
    return SETUP_TONE[status] ?? 'idle';
}

export default function Index({ repositories }: Props) {
    const { access, view } = useRepositoryAccess(repositories.length > 0, ['repositories']);
    const isConnected = access?.state !== 'not_connected';
    const isListShown = isConnected && repositories.length > 0;
    const actions = useMemo<PaletteAction[]>(() => (isConnected ? [{ id: 'repositories-add', label: 'Add repository', keywords: ['new', 'create', 'connect', 'github'], href: repos.create.url() }] : []), [isConnected]);
    useCommandPaletteActions('Repositories', actions);

    return (
        <>
            <Head title="Repositories" />
            <PageHeader
                crumbs={['Repositories']}
                actions={
                    isListShown ? (
                        <Button variant="primary" icon={<Plus size={13} />} onClick={() => router.visit(repos.create.url())}>
                            Add repository
                        </Button>
                    ) : undefined
                }
            />

            {/* The table can be wider than the page, so the keyboard must reach it to scroll. */}
            <div className="min-h-0 flex-1 overflow-auto" tabIndex={0} role="region" aria-label="Repositories">
                {isListShown && access?.state === 'late' && access.readAt !== null && (
                    <p className="m-3 rounded-control bg-warn-soft px-3.5 py-2.5 text-[13px]" role="status" data-testid="access-late">
                        GitHub does not answer. This list shows the access that Yak read at {clockTime(new Date(access.readAt))}. Yak keeps trying.
                    </p>
                )}
                {isListShown ? (
                    <StackedTable className="w-full">
                        <StackedThead>
                            <Tr>
                                <Th>Slug</Th>
                                <Th>Your access</Th>
                                <Th>CI system</Th>
                                <Th>Setup</Th>
                                <Th>Base</Th>
                                <Th>Status</Th>
                                <Th>Default</Th>
                                <Th className="text-right">Tasks (total)</Th>
                                <Th className="text-right">Tasks (7d)</Th>
                                <Th>PR review</Th>
                                <Th>Auto-approval</Th>
                            </Tr>
                        </StackedThead>
                        <StackedTbody>
                            {repositories.map((repo) => (
                                <StackedTr
                                    key={repo.slug}
                                    interactive
                                    data-testid={`repo-row-${repo.slug}`}
                                    {...rowLinkHandlers(repos.edit.url(repo.slug))}
                                    className={repo.isActive ? undefined : 'opacity-60'}
                                >
                                    <StackedTd label="Slug">
                                        <span className="inline-flex flex-wrap items-center gap-x-2 gap-y-1 md:flex-nowrap md:whitespace-nowrap">
                                            <span className="font-medium text-accent">{repo.slug}</span>
                                            {repo.isPublic && !repo.isVisibilityUnknown && <PublicRepoBadge />}
                                        </span>
                                        {repo.name !== repo.slug && <span className="block text-[11px] text-muted">{repo.name}</span>}
                                    </StackedTd>
                                    <StackedTd label="Your access">
                                        {repo.access === 'read' ? (
                                            <span title="You can read it on GitHub. A risky change that you ask for waits for somebody who can write to it.">Read</span>
                                        ) : (
                                            <span className="text-muted">{repo.access === 'admin' ? 'Admin' : 'Write'}</span>
                                        )}
                                    </StackedTd>
                                    <StackedTd label="CI system" className="text-muted">
                                        {repo.ciLabel}
                                    </StackedTd>
                                    <StackedTd label="Setup">
                                        <StatusPill tone={setupTone(repo.setupStatus)} label={ucfirst(repo.setupStatus)} pulse={repo.setupStatus === 'running'} />
                                    </StackedTd>
                                    <StackedTd label="Base">
                                        {repo.sandboxBaseVersion === null ? (
                                            <span className="text-faint" title="No sandbox template provisioned yet">
                                                &mdash;
                                            </span>
                                        ) : repo.sandboxBaseVersion === repo.currentBaseVersion ? (
                                            <Badge tone="ok" className="tnum">
                                                v{repo.sandboxBaseVersion}
                                            </Badge>
                                        ) : (
                                            <Badge tone="warn" className="tnum" title={`Template drift -- current yak-base is v${repo.currentBaseVersion}. Next task run will re-provision.`}>
                                                v{repo.sandboxBaseVersion} &rarr; v{repo.currentBaseVersion}
                                            </Badge>
                                        )}
                                    </StackedTd>
                                    <StackedTd label="Status">
                                        <StatusPill tone={repo.isActive ? 'ok' : 'idle'} label={repo.isActive ? 'Active' : 'Inactive'} />
                                    </StackedTd>
                                    <StackedTd label="Default">
                                        {repo.isDefault ? <Star size={14} className="fill-accent text-accent" /> : <span className="text-faint">&mdash;</span>}
                                    </StackedTd>
                                    <StackedTd label="Tasks (total)" className={cnCount(repo.tasksTotal)}>
                                        {repo.tasksTotal}
                                    </StackedTd>
                                    <StackedTd label="Tasks (7d)" className={cnCount(repo.tasks7d)}>
                                        {repo.tasks7d}
                                    </StackedTd>
                                    <StackedTd label="PR review">
                                        {repo.prReviewEnabled ? (
                                            <div className="flex flex-col gap-0.5">
                                                <Badge tone="ok" className="w-fit">
                                                    On
                                                </Badge>
                                                {repo.prReviews30d > 0 && <span className="text-[11px] text-muted">{repo.prReviews30d} in 30d</span>}
                                            </div>
                                        ) : (
                                            <span className="text-faint">&mdash;</span>
                                        )}
                                    </StackedTd>
                                    <StackedTd label="Auto-approval">
                                        {repo.approvalLevel === 1 ? (
                                            <span className="text-muted">Off</span>
                                        ) : (
                                            <Badge tone={repo.approvalMode === 'enforce' ? 'warn' : 'neutral'} className="tnum">
                                                DEFCON {repo.approvalLevel} · {repo.approvalMode === 'enforce' ? 'armed' : 'shadow'}
                                            </Badge>
                                        )}
                                    </StackedTd>
                                </StackedTr>
                            ))}
                        </StackedTbody>
                    </StackedTable>
                ) : (
                    view !== null && <div className="px-4 py-12 sm:py-16"><RepositoryAccessCard view={view} /></div>
                )}
            </div>
        </>
    );
}

function cnCount(value: number): string {
    return ['tnum md:text-right', value === 0 ? 'text-faint' : 'text-muted'].join(' ');
}

function ucfirst(value: string): string {
    return value.charAt(0).toUpperCase() + value.slice(1);
}

Index.layout = (page: ReactNode) => <AppLayout>{page}</AppLayout>;
