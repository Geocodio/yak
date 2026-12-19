import { Head } from '@inertiajs/react';
import type { ReactNode } from 'react';
import { SettingsLayout } from '@/layouts/SettingsLayout';
import type { PageProps } from '@/types/shared';

type Props = PageProps<{ guardrails: { defaults: Record<string, number | string>; ceilings: Record<string, number> } }>;

export default function Automations(_props: Props) {
    return <Head title="Automations" />;
}

Automations.layout = (page: ReactNode) => <SettingsLayout slug="automations">{page}</SettingsLayout>;
