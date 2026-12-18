import { useForm } from '@inertiajs/react';
import { Button, Field } from '@geocodio/console-ui';
import { AlertTriangle, Plus } from 'lucide-react';
import { useRef, type ReactNode } from 'react';
import { AccountName } from '@/components/accounts/AccountName';
import { AccountPicker } from '@/components/accounts/AccountPicker';
import { modelWithEffortLabel } from '@/components/accounts/accountAppearance';
import { RouteCellButton } from '@/components/accounts/routing/RouteCellButton';
import { TEAM_WORK, WORK_LABEL } from '@/components/accounts/routing/routes';
import { useRouting } from '@/components/accounts/routing/useRouting';
import { ModelPicker } from '@/components/accounts/ModelPicker';
import claudeAccount from '@/routes/repos/claude-account';
import { claudeAccounts as claudeAccountsPage } from '@/routes/settings';
import type { PickerAccount } from '@/types/claudeAccounts';
import type { RepositoryClaudeAccounts } from '@/types/repositories';

const pickerClass = 'h-8 w-full justify-start rounded-control border border-hair-strong bg-panel px-2.5 text-[13px] shadow-card hover:bg-panel-2';

function Section({ id, title, description, children }: { id: string; title: string; description: string; children: ReactNode }) {
    return (
        <section id={id} className="grid grid-cols-1 gap-4 border-b border-hair py-8 lg:grid-cols-[220px_1fr] lg:gap-8">
            <div>
                <h2 className="text-[13px] font-semibold">{title}</h2>
                <p className="mt-1 text-[12px] leading-relaxed text-muted">{description}</p>
            </div>
            <div className="flex flex-col gap-6">{children}</div>
        </section>
    );
}

function Alert({ tone, children }: { tone: 'warn' | 'fail'; children: ReactNode }) {
    return (
        <div className={`flex gap-2.5 rounded-control px-3 py-2.5 text-[12.5px] leading-snug ${tone === 'warn' ? 'bg-warn-soft' : 'bg-fail-soft'}`} role="alert">
            <AlertTriangle size={14} className={`mt-0.5 shrink-0 ${tone === 'warn' ? 'text-warn' : 'text-fail'}`} aria-hidden="true" />
            <div>{children}</div>
        </div>
    );
}

/**
 * Your account and model for this repository, and the accounts its team work runs on.
 * Both save on their own, independent of the save bar on the other sections.
 */
export function ClaudeAccountSection({ slug, data }: { slug: string; data: RepositoryClaudeAccounts }) {
    // The accounts page can put a person's threads on a shared account, and then that one is a choice here too.
    const mine = data.accounts.filter((account) => !account.isSystem || account.id === data.mySetting.accountId);
    const yakAccounts = data.accounts.filter((account) => account.isSystem);
    const mineForm = useForm({ claude_account_id: data.mySetting.accountId === null ? '' : String(data.mySetting.accountId), model: data.mySetting.model ?? '', effort: data.mySetting.effort ?? '' });

    const overallDefault = mine.find((account) => !account.isSystem && account.isDefault && (account.usable ?? true));
    const globalYak = yakAccounts.find((account) => account.id === data.globalSystemAccountId);
    const chosen = mine.find((account) => String(account.id) === mineForm.data.claude_account_id) ?? overallDefault;
    const brokenChoice = chosen && !(chosen.usable ?? chosen.status === 'active') ? chosen : null;
    const working: PickerAccount | undefined = (brokenChoice ? overallDefault : chosen) ?? globalYak;
    const effectiveEffort = mineForm.data.effort || working?.defaultEffort || null;
    const effectiveModel = mineForm.data.model || working?.defaultModel || data.models[0]?.family || 'sonnet';

    // A model change can clamp the effort in the same tick, so the second save must build on the first.
    const latestMine = useRef(mineForm.data);
    latestMine.current = mineForm.data;
    const saveMine = (next: { claude_account_id: string; model: string; effort: string }) => {
        latestMine.current = next;
        mineForm.transform(() => ({ claude_account_id: next.claude_account_id === '' ? null : Number(next.claude_account_id), model: next.model || null, effort: next.effort || null }));
        mineForm.setData(next);
        mineForm.put(claudeAccount.update.url(slug), { preserveScroll: true });
    };

    const { routing, route } = useRouting(data.routing, ['claudeAccounts']);

    const saveFailed = mineForm.hasErrors;
    const failureMessage = mineForm.errors.claude_account_id ?? mineForm.errors.model ?? mineForm.errors.effort;

    return (
        <>
            <Section id="claude-account" title="Your Claude account for this repo" description="Which of your Claude accounts runs the tasks you start here. Only you see and use this setting. Teammates pick their own.">
                {saveFailed && (
                    <Alert tone="fail">
                        <span className="font-medium">Could not save this setting.</span> {failureMessage} Your choice is still here, pick it again to retry.
                    </Alert>
                )}
                {mine.length === 0 ? (
                    <div className="flex flex-wrap items-center justify-between gap-x-6 gap-y-3 rounded-card border border-hair bg-panel px-4 py-3 shadow-card" data-testid="no-accounts">
                        <div className="max-w-[460px]">
                            <div className="text-[13px] font-medium">You have no Claude account yet</div>
                            <p className="mt-0.5 text-[12px] text-muted">Tasks you start here run on the shared Yak account{globalYak ? ` (${globalYak.name})` : ''} until you add your own.</p>
                        </div>
                        <a href={claudeAccountsPage.url()}>
                            <Button variant="secondary" icon={<Plus size={14} />}>Add an account</Button>
                        </a>
                    </div>
                ) : (
                    <>
                        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                            <Field label="Account">
                                <AccountPicker
                                    label="Account"
                                    className={pickerClass}
                                    value={mineForm.data.claude_account_id}
                                    onChange={(id) => saveMine({ ...mineForm.data, claude_account_id: id })}
                                    accounts={mine}
                                    defaultLabel={overallDefault ? `My default (${overallDefault.name})` : 'My default'}
                                    defaultAccount={overallDefault}
                                    disabled={mineForm.processing}
                                />
                            </Field>
                            <Field label="Model">
                                <ModelPicker
                                    models={data.models}
                                    value={mineForm.data.model}
                                    onChange={(value) => saveMine({ ...latestMine.current, model: value })}
                                    effort={mineForm.data.effort || null}
                                    onEffortChange={(value) => saveMine({ ...latestMine.current, effort: value ?? '' })}
                                    effortModel={effectiveModel}
                                    defaultLabel={`Account default (${modelWithEffortLabel(working?.defaultModel ?? data.models[0]?.family ?? null, effectiveEffort, data.models)})`}
                                    testId="repo-model"
                                />
                            </Field>
                        </div>
                        {brokenChoice && (
                            <Alert tone="warn">
                                <span className="font-medium">{brokenChoice.name} needs a new secret.</span> Until you replace it, tasks you start here run on {overallDefault ? `your default account, ${overallDefault.name}` : 'the shared Yak account'}.{' '}
                                <a href={claudeAccountsPage.url()} className="text-accent-text hover:underline">Replace the secret</a>
                            </Alert>
                        )}
                        {working && (
                            <p className="text-[12px] leading-relaxed text-muted" data-testid="resolved">
                                Tasks you start here run on <AccountName account={working} className="align-middle font-medium text-body" /> with <span className="font-medium text-body">{modelWithEffortLabel(effectiveModel, effectiveEffort, data.models)}</span>. You can pick a different account or model for one task in the new task form. A task keeps its account for its whole life.{' '}
                                <a href={data.docsUrl} target="_blank" rel="noopener noreferrer" className="text-accent-text hover:underline">How accounts work</a>
                            </p>
                        )}
                    </>
                )}
            </Section>

            {routing.repositories.length > 0 && (
                <Section id="team-work" title="Team work" description="The Claude account that runs each kind of work here.">
                    <div className="flex flex-col divide-y divide-hair rounded-card border border-hair bg-panel px-1 shadow-card" data-testid="team-work">
                        {TEAM_WORK.map((work) => (
                            <div key={work} className="py-1">
                                <RouteCellButton routing={routing} slug={slug} work={work} cell={routing.repositories[0].cells[work]} isLabelled onPick={(accountId) => route([{ repo: slug, work, claude_account_id: accountId }], `${WORK_LABEL[work]} saved`)} />
                            </div>
                        ))}
                    </div>
                    <a href={claudeAccountsPage.url()} className="self-start text-[12px] text-accent-text hover:underline">All repositories</a>
                </Section>
            )}
        </>
    );
}
