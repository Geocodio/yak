import { Link, router, useForm } from '@inertiajs/react';
import { FetchedSection } from '@/components/async/FetchedSection';
import { JobFailure } from '@/components/async/JobFailure';
import { PendingAction } from '@/components/async/PendingAction';
import type { RequiredChecks } from '@/types/approvals';
import { Badge, Button, Checkbox, ConfirmDialog, Skeleton, cn } from '@geocodio/console-ui';
import { useState, type ReactNode } from 'react';
import { ConfigSourceBadge, LockedField } from '@/components/repositories/ConfigSourceBadge';
import { CoOwnerGateStatus, CoOwnerGateStatusSkeleton } from '@/components/repositories/CoOwnerGateStatus';
import { DeepReviewOverrides } from '@/components/repositories/settings/DeepReviewOverrides';
import { PathExcludes } from '@/components/repositories/PathExcludes';
import { InstantToggle } from '@/components/repositories/settings/InstantToggle';
import { SectionSaveBar } from '@/components/repositories/settings/SectionSaveBar';
import { SectionIntro, SettingRow, SettingsCard } from '@/components/repositories/settings/SettingsCard';
import { AppLayout } from '@/layouts/AppLayout';
import { RepositorySettingsLayout } from '@/layouts/RepositorySettingsLayout';
import { useLeaveGuard } from '@/lib/useLeaveGuard';
import { useRouterAction } from '@/lib/useRouterAction';
import { show as showPrompt } from '@/routes/prompts';
import repos from '@/routes/repos';
import type { DeepReviewSettingsProps } from '@/types/reviewSettings';
import type { PageProps } from '@/types/shared';
import type { ActionRun, Fetched } from '@/types/async';
import type { CoOwnerGateStatus as CoOwnerGateStatusData, RepositoryDocsLinks, RepositoryOptions, YakConfig } from '@/types/repositories';
import type { RepositorySettingsHeader, ReviewRepository } from '@/types/repositorySettings';
import { useContentEntrance } from '@/lib/useContentEntrance';

type Props = PageProps<{
    header: RepositorySettingsHeader;
    repository: ReviewRepository;
    options: Pick<RepositoryOptions, 'defaultPathExcludes'>;
    docsLinks: RepositoryDocsLinks;
    coOwnerGate: Fetched<CoOwnerGateStatusData | null>;
    requiredChecks: Fetched<RequiredChecks>;
    yakConfig: Fetched<YakConfig>;
    deepReview: DeepReviewSettingsProps;
    canManage: boolean;
    actionRuns?: Record<string, ActionRun>;
}>;

export default function Review({ header, repository, docsLinks, coOwnerGate, requiredChecks, yakConfig: fetchedYakConfig, actionRuns, options, deepReview, canManage }: Props) {
    const yakConfig = fetchedYakConfig.data ?? undefined;
    const openPrsRun = actionRuns?.['review-open-prs'] ?? null;
    const openPrsResult = openPrsRun?.status === 'done' ? (openPrsRun.result as { message?: string; link?: { label: string; href: string } | null } | null) : null;
    const action = useRouterAction();
    const fileValues = yakConfig?.values;
    const isReadingConfig = yakConfig === undefined;
    const isPrReviewLocked = fileValues?.prReviewEnabled != null;
    const isPrReviewOn = isPrReviewLocked ? (fileValues?.prReviewEnabled as boolean) : repository.prReviewEnabled;
    const isPathExcludesLocked = fileValues?.pathExcludes != null;
    const lockedCount = [isPrReviewLocked, isPathExcludesLocked].filter(Boolean).length;

    const [isAskingOpenPrs, setIsAskingOpenPrs] = useState(false);
    const [reviewsOpenPrs, setReviewsOpenPrs] = useState(true);
    const [commitTurnOn, setCommitTurnOn] = useState<((extra?: Record<string, boolean>) => void) | null>(null);

    const form = useForm({
        path_excludes: repository.pathExcludes,
    });
    const { dialog } = useLeaveGuard(form.isDirty);

    const entrance = useContentEntrance(isReadingConfig);

    const save = () => {
        form.transform((data) => (isPathExcludesLocked ? {} : { path_excludes: data.path_excludes }));
        form.patch(repos.update.url(repository.slug), { preserveScroll: true, onSuccess: () => form.setDefaults() });
    };

    const discard = () => {
        form.reset();
        form.clearErrors();
    };

    return (
        <RepositorySettingsLayout header={header} yakConfig={fetchedYakConfig} actionRuns={actionRuns} reads={[coOwnerGate, requiredChecks]} liveProps={['coOwnerGate', 'requiredChecks']} active="review" dirtySections={form.isDirty ? ['review'] : []} branch={repository.defaultBranch}>
            <SectionIntro
                title="PR review"
                description={
                    lockedCount > 0
                        ? `${lockedCount} of 2 settings here come from .yak/config.yml. Those change through a pull request.`
                        : 'Yak reviews pull requests opened by people and other bots.'
                }
            />

            <SettingsCard docsHref={docsLinks.prReview}>
                {isReadingConfig ? (
                    <Skeleton className="h-14 w-full rounded-control" />
                ) : (
                    <InstantToggle
                        slug={repository.slug}
                        field="pr_review_enabled"
                        label="Review pull requests"
                        description={isPrReviewLocked ? 'Set by review.enabled in the file.' : 'Have Yak review every open, non-draft pull request on this repo.'}
                        checked={isPrReviewOn}
                        disabled={isPrReviewLocked}
                        badge={yakConfig && isPrReviewLocked ? <ConfigSourceBadge field="prReviewEnabled" config={yakConfig} fileName="config.yml" /> : undefined}
                        intercept={(next, commit) => {
                            if (!next) {
                                return false;
                            }

                            setCommitTurnOn(() => commit);
                            setIsAskingOpenPrs(true);

                            return true;
                        }}
                    />
                )}
                {repository.prReviewEnabled && isPrReviewOn && (
                    <SettingRow label="Review every open PR now" description="Queues a fresh review on every open, non-draft pull request.">
                        <div className="flex flex-col items-end gap-2">
                            <Button
                                data-testid="review-open-prs"
                                pending={openPrsRun?.status === 'pending' || action.isPending('review-open-prs')}
                                pendingLabel="Queueing reviews…"
                                onClick={() => action.run('review-open-prs', 'post', repos.reviewOpenPrs.url(repository.slug))}
                            >
                                Review open PRs
                            </Button>
                            {openPrsRun && <PendingAction run={openPrsRun} status="Listing open pull requests on GitHub and queueing reviews" />}
                            {openPrsResult && (
                                <p data-testid="review-open-prs-done" className="text-[12.5px] text-muted">
                                    {openPrsResult.message}{' '}
                                    {openPrsResult.link && (
                                        <Link href={openPrsResult.link.href} className="text-accent-text hover:underline">
                                            {openPrsResult.link.label}
                                        </Link>
                                    )}
                                </p>
                            )}
                        </div>
                    </SettingRow>
                )}
                {openPrsRun?.status === 'failed' && (
                    <JobFailure
                        title="Could not queue the reviews"
                        message={openPrsRun.message}
                        onRetry={() => action.run('review-open-prs', 'post', repos.reviewOpenPrs.url(repository.slug))}
                        isRetrying={action.isPending('review-open-prs')}
                    />
                )}
            </SettingsCard>

            {isReadingConfig && isPrReviewOn ? (
                <Skeleton className="mb-4 h-24 w-full rounded-card" />
            ) : isPrReviewOn && yakConfig && isPathExcludesLocked ? (
                <div className={entrance}><SettingsCard>
                    <LockedField label="PR review path filters" field="pathExcludes" config={yakConfig} fileName="config.yml" mono propose>
                        {fileValues?.pathExcludes?.join('\n') || 'None'}
                    </LockedField>
                </SettingsCard></div>
            ) : isPrReviewOn ? (
                <div className={cn('mb-4', entrance)}>
                    <PathExcludes value={form.data.path_excludes} defaults={options.defaultPathExcludes} onChange={(value) => form.setData('path_excludes', value)} />
                </div>
            ) : null}

            {isPrReviewOn && <DeepReviewOverrides slug={repository.slug} deepReview={deepReview} canManage={canManage} />}

            <div className="mb-4">
                <FetchedSection
                    fetched={coOwnerGate}
                    label={`Reading the co-owner gate from .yak/config.yml on ${repository.defaultBranch}…`}
                    source="GitHub"
                    testId="co-owner-gate-section"
                    skeleton={<CoOwnerGateStatusSkeleton branch={repository.defaultBranch} />}
                    onRetry={() => router.post(repos.config.refresh.url(repository.slug), {}, { preserveScroll: true })}
                >
                    {(status) => (status ? <CoOwnerGateStatus status={status} branch={repository.defaultBranch} /> : null)}
                </FetchedSection>
            </div>

            <div className="mb-4">
                <FetchedSection
                    fetched={requiredChecks}
                    label={`Reading the required status checks on ${repository.defaultBranch}…`}
                    source="GitHub"
                    testId="required-checks-section"
                    skeleton={<Skeleton className="h-14 w-full rounded-card" />}
                    onRetry={() => router.post(repos.config.refresh.url(repository.slug), {}, { preserveScroll: true })}
                >
                    {(checks) => (
                        <div data-testid="required-checks" className="flex flex-wrap items-center gap-2 rounded-card border border-hair bg-panel-2 p-4 text-[13px]">
                            <span className="font-medium">Required status checks on {repository.defaultBranch}</span>
                            {checks.present && checks.names.length > 0 ? (
                                checks.names.map((name) => <Badge key={name} tone="neutral">{name}</Badge>)
                            ) : (
                                <span className="text-muted">{checks.present ? 'Present.' : 'None. Yak cannot arm approvals until the branch requires one.'}</span>
                            )}
                        </div>
                    )}
                </FetchedSection>
            </div>

            <SettingsCard>
                <SettingRow label="Review prompts" description="The prompts are shared by every repository.">
                    <div className="flex flex-wrap gap-3 text-[12px]">
                        <Link className="text-accent-text hover:underline" href={showPrompt.url('tasks-review')}>Edit PR review prompt</Link>
                        <Link className="text-accent-text hover:underline" href={showPrompt.url('tasks-risk-profile')}>Edit concerns prompt</Link>
                    </div>
                </SettingRow>
            </SettingsCard>

            <SectionSaveBar isDirty={form.isDirty} processing={form.processing} disabled={isReadingConfig} onSave={save} onDiscard={discard} />
            {dialog}
            <ConfirmDialog
                open={isAskingOpenPrs}
                onOpenChange={setIsAskingOpenPrs}
                title="Turn on PR review?"
                destructive={false}
                confirmLabel="Turn on"
                confirmTestId="review-turn-on-confirm"
                body={
                    <div className="flex flex-col gap-3">
                        <p>Yak will review new pull requests on this repository.</p>
                        <Checkbox label="Also review the open PRs" checked={reviewsOpenPrs} onCheckedChange={setReviewsOpenPrs} data-testid="review-open-prs-checkbox" />
                    </div>
                }
                onConfirm={() => {
                    commitTurnOn?.({ apply_to_open_prs: reviewsOpenPrs });
                    setIsAskingOpenPrs(false);
                }}
            />
        </RepositorySettingsLayout>
    );
}

Review.layout = (page: ReactNode) => <AppLayout>{page}</AppLayout>;
