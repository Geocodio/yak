import { CalendarClock, Activity, Webhook, Zap } from 'lucide-react';
import type { AutomationTrigger } from '@/types/automations';

const ICONS = { time: CalendarClock, call: Webhook, check: Activity, event: Zap } as const;

/** The small square that says how an automation starts. */
export function TriggerTile({ trigger }: { trigger: AutomationTrigger }) {
    const Icon = ICONS[trigger];

    return (
        <span className="grid size-[30px] shrink-0 place-items-center rounded-lg bg-panel-2 text-muted" aria-hidden="true">
            <Icon size={16} />
        </span>
    );
}
