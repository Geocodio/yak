import { Button, Toggle } from '@geocodio/console-ui';
import { Lock, Trash2 } from 'lucide-react';
import { useState } from 'react';
import type { NameOnlyAutomation } from '@/types/automations';
import { switchAutomation } from './automationActions';

/** An automation on the personal account of somebody else: an admin sees that it exists, and may turn it off or delete it. */
export function NameOnlyItem({ row, onDelete }: { row: NameOnlyAutomation; onDelete: () => void }) {
    const [isSwitching, setIsSwitching] = useState(false);
    const person = row.createdBy ?? 'the person who set it up';

    return (
        <div className="flex items-center gap-3 px-3.5 py-2.5 sm:gap-3.5" data-testid="automation-name-only" data-automation={row.id}>
            <span className="grid size-[30px] shrink-0 place-items-center rounded-lg bg-panel-2 text-muted" aria-hidden="true"><Lock size={16} /></span>
            <div className="min-w-0 flex-1">
                <p className="truncate text-[13.5px] font-medium text-body">{row.name}</p>
                <p className="text-[12.5px] text-muted wrap-anywhere">Runs on a personal account. Only {person} sees what it does.</p>
            </div>
            <Button variant="tertiary" icon={<Trash2 size={14} aria-hidden="true" />} aria-label={`Delete ${row.name}`} onClick={onDelete} className="max-sm:h-11" data-testid="name-only-delete"><span className="max-sm:sr-only">Delete</span></Button>
            <Toggle
                checked={row.isActive}
                label={`${row.name} is ${row.isActive ? 'on' : 'off'}`}
                disabled={!row.isActive || isSwitching}
                title={row.isActive ? undefined : `Only ${person} can turn it on`}
                onCheckedChange={() => {
                    setIsSwitching(true);
                    switchAutomation(row.id, false, {}, () => setIsSwitching(false));
                }}
                data-testid="automation-switch"
            />
            <span className="w-6 shrink-0" aria-hidden="true" />
        </div>
    );
}
