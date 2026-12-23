import { PageHeader } from '@geocodio/console-ui';
import type { ReactNode } from 'react';
import { SETTINGS_SECTIONS, type SettingsSlug } from '@/components/shell/settingsSections';
import { AppLayout } from '@/layouts/AppLayout';

export function SettingsLayout({ slug, action, children }: { slug: SettingsSlug; action?: ReactNode; children: ReactNode }) {
    const item = SETTINGS_SECTIONS.flatMap((section) => section.items).find((candidate) => candidate.slug === slug);
    const label = item?.label ?? 'Settings';
    const isWide = slug === 'video' || slug === 'channels' || slug === 'claude-accounts' || slug === 'people';

    return (
        <AppLayout>
            <PageHeader crumbs={['Settings', label]} />
            <div className="min-h-0 flex-1 overflow-auto">
                <div className={`mx-auto w-full px-4 py-8 sm:px-8 ${isWide ? 'max-w-5xl' : slug === 'agents-md' ? 'max-w-[820px]' : slug === 'limits' ? 'max-w-[640px]' : slug === 'look' ? 'max-w-[964px]' : 'max-w-[560px]'}`}>
                    <div className="mb-6 flex flex-wrap items-start justify-between gap-x-4 gap-y-3">
                        <div className="min-w-0">
                            <h1 className="text-[18px] font-semibold">{label}</h1>
                            {item?.description ? <p className="text-muted">{item.description}</p> : null}
                        </div>
                        {action}
                    </div>
                    {children}
                </div>
            </div>
        </AppLayout>
    );
}
