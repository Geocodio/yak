import { Link } from '@inertiajs/react';
import { Check } from 'lucide-react';
import { useState } from 'react';
import { CallAddressCard } from '@/components/automations/CallAddressCard';
import { DraftCard } from '@/components/automations/DraftCard';
import type { AutomationCard as AutomationCardData } from '@/types/redesign';

type Props = {
    card: AutomationCardData;
    /** Moves the person to the message field; null where they cannot write to Yak. */
    onAskForChanges: (() => void) | null;
    /** Told whether the last try to turn it on failed, for the line that stands in for the card while it is out of view. */
    onFailedChange: (hasFailed: boolean) => void;
};

/** An automation that this thread proposed. Nothing runs until a person turns it on here or on its page; after that one line says that it is on. */
export function AutomationCard({ card, onAskForChanges, onFailedChange }: Props) {
    // The server sends the secret address once, so it is kept here while the page reloads its parts.
    const [callUrl, setCallUrl] = useState<string | null>(null);

    if (card.isActive) {
        return (
            <>
                <p className="row-enter flex flex-wrap items-center gap-x-2 gap-y-0.5 text-[13px] text-muted" role="status" data-testid="thread-automation-on">
                    <span className="inline-flex min-w-0 items-center gap-1.5"><Check size={14} className="shrink-0 text-ok" aria-hidden="true" /><span className="min-w-0 wrap-anywhere"><span className="font-medium text-body">{card.name}</span> is on.</span></span>
                    <Link href={card.url} className="text-accent-text hover:underline">See it</Link>
                </p>
                {callUrl !== null && <CallAddressCard url={callUrl} />}
            </>
        );
    }

    return <DraftCard card={card} onAskForChanges={onAskForChanges} onFailedChange={onFailedChange} onCallUrl={setCallUrl} />;
}
