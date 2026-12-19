import { Head, Link, router, usePoll } from '@inertiajs/react';
import { PageHeader } from '@geocodio/console-ui';
import { useEffect, useMemo, useRef, useState } from 'react';
import { AutomationRows } from '@/components/automations/AutomationRows';
import { CallAddressCard } from '@/components/automations/CallAddressCard';
import { DescribeBox } from '@/components/automations/DescribeBox';
import { DrawingBoard } from '@/components/automations/DrawingBoard';
import { listRows } from '@/components/automations/listRows';
import { NeedsYou } from '@/components/automations/NeedsYou';
import { RunLegend } from '@/components/automations/RunStrip';
import { homeZone } from '@/components/automations/schedule';
import { SetupRunCard } from '@/components/automations/SetupRunCard';
import { Templates } from '@/components/automations/Templates';
import { AppLayout } from '@/layouts/AppLayout';
import { repos } from '@/routes';
import type { AutomationsPageProps } from '@/types/automations';
import type { PageProps } from '@/types/shared';

const LIVE_ONLY = ['automations', 'builtInRows', 'builtIns', 'needsYou', 'settingUp'];

export default function Index({ automations, builtInRows, builtIns, needsYou, settingUp, hasRepositories, callUrl }: PageProps<AutomationsPageProps>) {
    // Runs, questions and the setup run arrive while the page is open; a partial reload keeps what is typed.
    usePoll(15000, { only: LIVE_ONLY });

    const [text, setText] = useState('');
    const textareaRef = useRef<HTMLTextAreaElement>(null);
    const isDrawing = settingUp.some((run) => run.state === 'drawing' || run.state === 'waiting');
    const rows = useMemo(() => listRows({ automations, builtInRows, builtIns }, { zone: homeZone() }), [automations, builtInRows, builtIns]);
    const isEmpty = rows.every((row) => row.isBuiltIn);

    // A run that is drawing finishes in a minute or two, so the page looks more often than it does at rest.
    useEffect(() => {
        if (!isDrawing) {
            return undefined;
        }
        const timer = window.setInterval(() => router.reload({ only: LIVE_ONLY }), 4000);

        return () => window.clearInterval(timer);
    }, [isDrawing]);

    const describe = (
        <>
            <DescribeBox text={text} onTextChange={setText} isHero={isEmpty} isAvailable={hasRepositories} textareaRef={textareaRef} />
            {!hasRepositories && (
                <p className="mt-2.5 px-1 text-[12.5px] text-muted" data-testid="automation-no-repositories">
                    Yak needs a repository to look at first. <Link href={repos.url()} className="text-accent-text underline underline-offset-2">Add one</Link>, then describe what to keep an eye on.
                </p>
            )}
            <Templates
                isCentered={isEmpty}
                onPick={(template) => {
                    setText(template.text);
                    textareaRef.current?.focus();
                }}
            />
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
                        <div className="max-w-[760px]">{describe}</div>
                    )}

                    {rows.length > 0 && (
                        <section aria-labelledby="automations-heading" className="mt-8">
                            <div className="mb-2 flex items-baseline gap-2 px-1">
                                <h2 id="automations-heading" className="text-[14px] font-semibold text-body">{isEmpty ? 'Yak already does these' : 'Automations'}</h2>
                                <span className="tnum text-[12.5px] text-faint">{rows.length}</span>
                            </div>
                            <AutomationRows rows={rows} />
                            <RunLegend />
                        </section>
                    )}
                </div>
            </div>
        </AppLayout>
    );
}
