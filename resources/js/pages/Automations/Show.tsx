import { Head } from '@inertiajs/react';
import { PageHeader } from '@geocodio/console-ui';
import { AppLayout } from '@/layouts/AppLayout';
import type { PageProps } from '@/types/shared';

type Props = PageProps<{ automation: { id: string; name: string } }>;

export default function Show({ automation }: Props) {
    return (
        <AppLayout>
            <Head title={automation.name} />
            <PageHeader crumbs={['Automations', automation.name]} />

            <div className="flex-1 overflow-auto p-4 sm:p-5">
                <div className="mx-auto w-full max-w-[980px]" data-testid="automation-page">
                    <h1 className="text-[18px] font-semibold">{automation.name}</h1>
                </div>
            </div>
        </AppLayout>
    );
}
