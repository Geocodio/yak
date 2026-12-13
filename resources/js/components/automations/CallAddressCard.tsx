import { toast } from '@geocodio/console-ui';
import { Copy, X } from 'lucide-react';
import { useState } from 'react';

/** The secret address of a call automation. It is shown once, because only a hash of it is kept. */
export function CallAddressCard({ url }: { url: string }) {
    const [isDismissed, setIsDismissed] = useState(false);

    if (isDismissed) {
        return null;
    }

    const copy = () => {
        navigator.clipboard.writeText(url).then(
            () => toast.success('Copied the address'),
            () => toast.error('Could not copy the address. Select it and copy by hand.'),
        );
    };

    return (
        <section className="mt-5 rounded-xl border border-hair-strong bg-panel p-3.5 text-[13px]" aria-label="Secret address" data-testid="automation-call-address">
            <div className="flex items-start gap-2">
                <div className="min-w-0 flex-1">
                    <h3 className="text-[13.5px] font-semibold text-body">The address that starts your automation</h3>
                    <p className="mt-0.5 text-muted">Send a POST request here to start it. This is the only time Yak shows it. Turn the automation off and on to get a new one.</p>
                </div>
                <button type="button" onClick={() => setIsDismissed(true)} aria-label="Hide the address" className="grid size-7 shrink-0 cursor-pointer place-items-center rounded-md text-faint hover:bg-panel-2 hover:text-body">
                    <X size={15} aria-hidden="true" />
                </button>
            </div>
            <div className="mt-2 flex items-center gap-2">
                <code className="min-w-0 flex-1 select-all break-all rounded-lg border border-hair bg-app px-2.5 py-1.5 font-mono text-[12px] text-body">{url}</code>
                <button type="button" onClick={copy} className="inline-flex h-8 shrink-0 cursor-pointer items-center gap-1.5 rounded-lg border border-hair bg-panel px-2.5 text-[12.5px] font-medium text-body hover:border-hair-strong">
                    <Copy size={13} aria-hidden="true" />
                    Copy
                </button>
            </div>
        </section>
    );
}
