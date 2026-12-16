import { router } from '@inertiajs/react';
import { Select } from '@geocodio/console-ui';
import { useState } from 'react';
import { Card } from '@/components/accounts/AccountsSection';
import { preferences } from '@/routes/settings/notifications';

const OPTIONS = [
    { value: '0', label: 'Off' },
    { value: '3', label: '3 days' },
    { value: '7', label: '7 days' },
    { value: '14', label: '14 days' },
    { value: '30', label: '30 days' },
];

/** After how many quiet days a thread of yours fades in the sidebar, moves to Collecting dust and sends one push. */
export function DustSetting({ days }: { days: number }) {
    const [optimistic, setOptimistic] = useState(String(days));

    const change = (value: string | null) => {
        if (value === null) {
            return;
        }
        setOptimistic(value);
        router.put(preferences.url(), { dust_after_days: Number(value) }, { preserveScroll: true, onError: () => setOptimistic(String(days)) });
    };

    return (
        <Card className="flex items-center justify-between gap-4 px-4 py-3.5" data-testid="dust-setting">
            <label htmlFor="dust-after-days" className="text-[13px] font-medium">Collecting dust after</label>
            <Select id="dust-after-days" className="w-[130px]" options={OPTIONS} value={optimistic} onChange={change} data-testid="dust-after-days" />
        </Card>
    );
}
