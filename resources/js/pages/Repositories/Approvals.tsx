import { router, useForm } from '@inertiajs/react';
import { Button } from '@geocodio/console-ui';
import { CircleAlert, ExternalLink, RefreshCw, WifiOff } from 'lucide-react';
import repos from '@/routes/repos';
import { useState, type ReactNode } from 'react';
import { JobFailure } from '@/components/async/JobFailure';
import { PendingAction } from '@/components/async/PendingAction';
import { Callout } from '@/components/approvals/Callout';
import { approvedCountsByLevel } from '@/components/approvals/levels';
import { LaunchControl } from '@/components/approvals/LaunchControl';
import { LevelHero } from '@/components/approvals/LevelHero';
import { OpenPullRequests } from '@/components/approvals/OpenPullRequests';
import { LevelLever } from '@/components/approvals/LevelLever';
import { OrderBar } from '@/components/approvals/OrderBar';
import { ProtectedAssets } from '@/components/approvals/ProtectedAssets';
import { ShadowLog } from '@/components/approvals/ShadowLog';
import { StandDown } from '@/components/approvals/StandDown';
import { AppLayout } from '@/layouts/AppLayout';
import { RepositorySettingsLayout } from '@/layouts/RepositorySettingsLayout';
import { useLeaveGuard } from '@/lib/useLeaveGuard';
import type { RepositorySettingsHeader } from '@/types/repositorySettings';
import type { ActionRun, Fetched } from '@/types/async';
import type { YakConfig } from '@/types/repositories';
import type { PageProps } from '@/types/shared';
import type { ApprovalLevel, ApprovalMode, ApprovalsPage } from '@/types/approvals';

/** Arming runs once per level (`arm-approvals:3`); the page shows the latest one. */
function latestArmRun(actionRuns: Record<string, ActionRun>): ActionRun | null {
    return Object.values(actionRuns)
        .filter((run) => run.kind.startsWith('arm-approvals'))
        .sort((a, b) => b.id - a.id)[0] ?? null;
}

export default function Approvals({ header, yakConfig: fetchedYakConfig, actionRuns, repository, approval, concerns, shadow, openPullRequests, requiredChecks, concernsPullRequest, repositoryHolds: fetchedHolds }: PageProps<ApprovalsPage & { header: RepositorySettingsHeader; yakConfig: Fetched<YakConfig> }>) {
    const yakConfig = fetchedYakConfig.data ?? undefined;
    const repositoryHolds = fetchedHolds.data ?? undefined;
    const pullRequest = concernsPullRequest.data?.pullRequest ?? null;
    const armRun = latestArmRun(actionRuns);
    const form = useForm<{ level: ApprovalLevel; mode: ApprovalMode }>({ level: approval.level, mode: approval.mode });
    const [isStandingDown, setIsStandingDown] = useState(false);
    const live = { level: approval.level, mode: approval.mode };
    const draft = form.data;
    const isDirty = draft.level !== live.level || draft.mode !== live.mode;
    const { dialog } = useLeaveGuard(isDirty);
    const hasChecked = openPullRequests.checkedAt !== null || openPullRequests.rows.length > 0;
    const countsByLevel = approvedCountsByLevel(openPullRequests.rows, repositoryHolds ?? []);
    const openCounts = repositoryHolds !== undefined && hasChecked && openPullRequests.rows.length > 0 ? { byLevel: countsByLevel, total: openPullRequests.rows.length } : undefined;
    const isArmed = draft.level > 1 && draft.mode === 'enforce';

    const pickLevel = (level: ApprovalLevel) => {
        form.clearErrors();
        form.setData({ level, mode: level === 1 ? 'shadow' : draft.mode });
    };
    const setArmed = (armed: boolean) => {
        form.clearErrors();
        form.setData('mode', armed ? 'enforce' : 'shadow');
    };
    const save = () =>
        form.put(repository.updateUrl, {
            preserveScroll: true,
            onSuccess: (page) => {
                const props = page.props as unknown as ApprovalsPage;

                // Arming waits for the background check of branch protection, so the draft stays until it answers.
                if (latestArmRun(props.actionRuns)?.status !== 'pending') {
                    form.setData({ level: props.approval.level, mode: props.approval.mode });
                }

                form.clearErrors();
            },
        });
    const standDown = () => {
        setIsStandingDown(true);
        router.put(repository.updateUrl, { level: 1, mode: 'shadow' }, {
            preserveScroll: true,
            onSuccess: () => form.setData({ level: 1, mode: 'shadow' }),
            onFinish: () => setIsStandingDown(false),
        });
    };

    return (
        <RepositorySettingsLayout header={header} yakConfig={fetchedYakConfig} actionRuns={actionRuns} reads={[requiredChecks, concernsPullRequest, fetchedHolds]} liveProps={['requiredChecks', 'concernsPullRequest', 'repositoryHolds', 'approval', 'header']} active="approvals" dirtySections={isDirty ? ['approvals'] : []} branch={repository.defaultBranch}>
            {dialog}
            <div className="flex flex-col gap-5">
                <header>
                    <h2 className="text-[18px] font-bold">How much may Yak approve on its own?</h2>
                    <p className="mt-1 max-w-[720px] text-[14px] text-muted">
                        Yak reviews every pull request. This lever sets which clean ones it may also approve, so people only review critical code. A human always merges.
                    </p>
                </header>
                <LevelHero approval={approval} draft={draft} isDirty={isDirty} />
                {repositoryHolds !== undefined && repositoryHolds.length > 0 && (
                    <div data-testid="approvals-repository-holds">
                        <Callout tone="warn" icon={<CircleAlert size={16} aria-hidden="true" className="text-warn" />}>
                            <p className="font-semibold">Blocks every PR</p>
                            <ul className="list-disc pl-[18px]">
                                {repositoryHolds.map((hold) => <li key={hold}>{hold}</li>)}
                            </ul>
                            {concerns.state !== 'ready' && pullRequest && (
                                <a href={pullRequest.url} target="_blank" rel="noopener noreferrer" className="inline-flex items-center gap-1 font-semibold underline">
                                    Review PR #{pullRequest.number} <ExternalLink size={13} aria-hidden="true" />
                                </a>
                            )}
                        </Callout>
                    </div>
                )}
                <div className="flex flex-wrap items-start gap-5">
                    <LevelLever liveLevel={live.level} draftLevel={draft.level} isArmed={isArmed} openCounts={openCounts} onPick={pickLevel} />
                    <LaunchControl repository={repository} requiredChecks={requiredChecks} concerns={concerns} shadow={shadow} draftLevel={draft.level} isArmed={isArmed} onArmedChange={setArmed}>
                        {armRun?.status === 'pending' && <PendingAction run={armRun} status="Checking required status checks on GitHub before arming" />}
                        {armRun?.status === 'failed' && <JobFailure title="Could not arm" message={armRun.message} onRetry={save} isRetrying={form.processing} />}
                        <StandDown isAlreadyDown={live.level === 1} isPending={isStandingDown} isBusy={form.processing} onStandDown={standDown} />
                    </LaunchControl>
                </div>
                {repositoryHolds === undefined ? (
                    fetchedHolds.state === 'unreachable' ? (
                        <div data-testid="open-prs-unreachable" role="status" className="flex items-center gap-2 rounded-card border border-hair bg-warn-soft px-4 py-3 text-[13px] text-warn">
                            <WifiOff size={14} className="shrink-0" aria-hidden="true" />
                            <span className="min-w-0 flex-1">Could not reach GitHub to read the repository-wide rules.</span>
                            <Button icon={<RefreshCw size={13} />} onClick={() => router.post(repos.config.refresh.url(repository.slug), {}, { preserveScroll: true })}>
                                Retry
                            </Button>
                        </div>
                    ) : (
                        <p data-testid="open-prs-loading" className="text-[14px] text-muted">Reading the repository-wide rules from GitHub.</p>
                    )
                ) : (
                    <OpenPullRequests repository={repository} data={openPullRequests} repositoryHolds={repositoryHolds} level={draft.level} />
                )}
                <ShadowLog shadow={shadow} liveLevel={live.level} />
                <ProtectedAssets repository={repository} concerns={concerns} pullRequest={pullRequest} />
                {isDirty && (
                    <OrderBar live={live} draft={draft} slug={repository.slug} isSaving={form.processing || isStandingDown} approvedDelta={openCounts ? countsByLevel[draft.level - 1] - countsByLevel[live.level - 1] : undefined} error={form.errors.mode ?? form.errors.level} onDiscard={() => { form.setData(live); form.clearErrors(); }} onTransmit={save} />
                )}
            </div>
        </RepositorySettingsLayout>
    );
}

Approvals.layout = (page: ReactNode) => <AppLayout>{page}</AppLayout>;
