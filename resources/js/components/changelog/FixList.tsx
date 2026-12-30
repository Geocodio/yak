import { Check, Wrench } from 'lucide-react';
import type { ChangelogEntryData } from '@/types/changelog';

/** The fixes of one day, under one quiet heading. A fix is its title alone. */
export function FixList({ fixes }: { fixes: ChangelogEntryData[] }) {
    return (
        <div className="flex flex-col gap-2.5 rounded-[14px] bg-panel-2 p-4 @2xl:px-[22px]" data-testid="changelog-fixes">
            <h3 className="flex items-center gap-2 text-[12px] font-semibold uppercase tracking-[0.05em] text-muted">
                <Wrench size={13} aria-hidden />
                Smaller fixes
            </h3>
            <ul className="flex flex-col gap-[7px]">
                {fixes.map((fix) => (
                    <li key={fix.slug} className="flex gap-2.5 text-[13.5px] leading-normal text-body/80">
                        <Check size={14} strokeWidth={2.6} aria-hidden className="mt-0.5 shrink-0 text-ok" />
                        <span>{fix.title}</span>
                    </li>
                ))}
            </ul>
        </div>
    );
}
