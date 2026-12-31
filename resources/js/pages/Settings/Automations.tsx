import { Head } from '@inertiajs/react';
import type { ReactNode } from 'react';
import { DigestSettings, type DigestValues } from '@/components/automations/DigestSettings';
import { PrBudgets } from '@/components/automations/PrBudgets';
import { TeamLimits, type Guardrails } from '@/components/automations/TeamLimits';
import { AppLayout } from '@/layouts/AppLayout';
import { SettingsLayout } from '@/layouts/SettingsLayout';
import type { PageProps } from '@/types/shared';

type Props = PageProps<{ canEditTeam: boolean; guardrails: Guardrails; repositories: { slug: string; prBudget: number }[]; digest: DigestValues }>;

export default function Automations({ canEditTeam, guardrails, repositories, digest }: Props) {
    return (
        <>
            <Head title="Automation limits" />
            <div className="flex flex-col gap-8 text-[13px]">
                <DigestSettings digest={digest} />
                <TeamLimits guardrails={guardrails} canEdit={canEditTeam} />
                {canEditTeam && <PrBudgets repositories={repositories} />}
            </div>
        </>
    );
}

Automations.layout = (page: ReactNode) => <AppLayout><SettingsLayout slug="automations">{page}</SettingsLayout></AppLayout>;
