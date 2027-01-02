import { Head, Link, router, usePoll } from '@inertiajs/react';
import { PageHeader } from '@geocodio/console-ui';
import { useEffect, useMemo, useRef, useState } from 'react';
import { AutomationRows } from '@/components/automations/AutomationRows';
import { CallAddressCard } from '@/components/automations/CallAddressCard';
import { DescribeBox } from '@/components/automations/DescribeBox';
import { DrawingBoard } from '@/components/automations/DrawingBoard';
import { groupRows } from '@/components/automations/listGroups';
import { listRows } from '@/components/automations/listRows';
import { NeedsYou, OUTLINE_BUTTON } from '@/components/automations/NeedsYou';
import { RunLegend } from '@/components/automations/RunStrip';
import { homeZone } from '@/components/automations/schedule';
import { SetupRunCard } from '@/components/automations/SetupRunCard';
import { Templates } from '@/components/automations/Templates';
import { TEMPLATES, type Template } from '@/components/automations/templateList';
import { AppLayout } from '@/layouts/AppLayout';
import { repos } from '@/routes';
import type { AutomationsPageProps } from '@/types/automations';
import type { PageProps } from '@/types/shared';

const LIVE_ONLY = ['automations', 'builtInRows', 'builtIns', 'needsYou', 'settingUp', 'automationCount'];

export default function Index({ automations, builtInRows, builtIns, needsYou, settingUp, hasRepositories, callUrl }: PageProps<AutomationsPageProps>) {
    // Runs, questions and the setup run arrive while the page is open; a partial reload keeps what is typed.
    usePoll(15000, { only: LIVE_ONLY });

    const [text, setText] = useState('');
    const [pending, setPending] = useState<Template | null>(null);
    const textareaRef = useRef<HTMLTextAreaElement>(null);
    const isDrawing = settingUp.some((run) => run.state === 'drawing' || run.state === 'waiting');
    const rows = useMemo(() => listRows({ automations, builtInRows, builtIns }, { zone: homeZone() }), [automations, builtInRows, builtIns]);
    const groups = useMemo(() => groupRows(rows, needsYou.map((item) => item.automationId)), [rows, needsYou]);
    const isEmpty = rows.every((row) => row.isBuiltIn);

    // A run that is drawing finishes in a minute or two, so the page looks more often than it does at rest.
    useEffect(() => {
        if (!isDrawing) {
            return undefined;
        }
        const timer = window.setInterval(() => router.reload({ only: LIVE_ONLY }), 4000);

        return () => window.clearInterval(timer);
    }, [isDrawing]);

    const write = (template: Template) => {
        setText(template.text);
        setPending(null);
        textareaRef.current?.focus();
    };

    // A typed sentence is never overwritten without asking; an empty box or an unchanged idea is.
    const pick = (template: Template) => {
        if (text.trim() === '' || TEMPLATES.some((one) => one.text === text)) {
            write(template);
        } else {
            setPending(template);
        }
    };

    const describe = (
        <>
            <DescribeBox text={text} onTextChange={setText} isHero={isEmpty} isAvailable={hasRepositories} textareaRef={textareaRef} />
            {!hasRepositories && (
                <p className="mt-2.5 px-1 text-[12.5px] text-muted" data-testid="automation-no-repositories">
                    Yak needs a repository to look at first. <Link href={repos.url()} className="text-accent-text underline underline-offset-2">Add one</Link>, then describe what to keep an eye on.
                </p>
            )}
            {pending !== null && (
                <div key={pending.key} role="group" aria-label="Replace what you wrote?" className="row-enter mt-2.5 flex flex-wrap items-center gap-2 px-1 text-[13px] text-body" data-testid="automation-replace">
                    <span>Replace what you wrote?</span>
                    <button type="button" className={OUTLINE_BUTTON} onClick={() => write(pending)} data-testid="automation-replace-yes">Replace</button>
                    {/* The idea was picked below the box, so the focus also brings the question into view. */}
                    <button
                        type="button"
                        autoFocus
                        className={OUTLINE_BUTTON}
                        onClick={() => {
                            setPending(null);
                            textareaRef.current?.focus();
                        }}
                        data-testid="automation-replace-no"
                    >
                        Keep
                    </button>
                </div>
            )}
        </>
    );

    return (
        <AppLayout>
            <Head title="Automations" />
            <PageHeader crumbs={['Automations']} />

            <div className="flex-1 overflow-auto p-4 sm:p-5">
                <div className="mx-auto w-full max-w-[980px]" data-testid="automations-page">
                    {callUrl !== null && <CallAddressCard url={callUrl} />}

                    {needsYou.length > 0 && <NeedsYou items={needsYou} />}

                    {settingUp.length > 0 && (
                        <div className="mb-5 grid gap-2.5" data-testid="automations-setting-up">
                            {settingUp.map((run) => <SetupRunCard key={run.threadId} run={run} />)}
                        </div>
                    )}

                    {isEmpty ? (
                        <div className="mx-auto max-w-[620px] pb-2 pt-3 sm:pt-6" data-testid="automations-empty">
                            <DrawingBoard isDrawing={false} className="mb-6 max-sm:mb-4" />
                            {describe}
                        </div>
                    ) : (
                        <div>{describe}</div>
                    )}

                    <Templates onPick={pick} />

                    {rows.length > 0 && (
                        <section aria-labelledby="automations-heading" className="@container mt-8">
                            <div className="mb-2 flex items-baseline gap-2 px-1">
                                <h2 id="automations-heading" className="text-[14px] font-semibold text-body">{isEmpty ? 'Yak already does these' : 'Automations'}</h2>
                                <span className="tnum text-[12.5px] text-faint">{rows.length}</span>
                            </div>
                            <AutomationRows groups={groups} />
                            <RunLegend />
                        </section>
                    )}
                </div>
            </div>
        </AppLayout>
    );
}
