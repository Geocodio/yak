import { Button } from '@geocodio/console-ui';
import { router, usePage } from '@inertiajs/react';
import { CircleAlert, RefreshCw } from 'lucide-react';
import { useState } from 'react';
import { useEmbed } from '@/embed/useEmbed';
import { csrfToken } from '@/lib/csrfToken';
import { discard, retry } from '@/routes/threads/messages';
import type { ActionRun } from '@/types/async';

async function post(url: string): Promise<{ text?: string } | null> {
    const response = await fetch(url, { method: 'POST', headers: { Accept: 'application/json', 'X-XSRF-TOKEN': csrfToken(), 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' });

    return response.ok ? ((await response.json().catch(() => ({}))) as { text?: string }) : null;
}

/**
 * A message that Yak could not send, with Retry and Edit. Until then the waiting row says what happens to the message.
 */
export function SendFailure({ threadId, onEdit }: { threadId: string; onEdit?: (text: string) => void }) {
    const run = usePage<{ sendRun?: ActionRun | null }>().props.sendRun ?? null;
    const [isBusy, setIsBusy] = useState(false);
    // The app shell has no composer to hand the text back to, so it offers Retry only.
    const isEmbedded = useEmbed() !== null;

    if (run?.status !== 'failed') {
        return null;
    }

    const settle = async (url: string, afterwards?: (body: { text?: string }) => void) => {
        setIsBusy(true);
        const body = await post(url).catch(() => null);
        setIsBusy(false);

        if (body !== null) {
            afterwards?.(body);
            router.reload({ only: ['sendRun', 'messages', 'composer'] });
        }
    };

    return (
        <div data-testid="send-failure" role="alert" className="flex items-start gap-2 rounded-card border border-hair bg-fail-soft px-3 py-2.5 text-[12.5px]">
            <CircleAlert size={14} className="mt-0.5 shrink-0 text-fail" aria-hidden="true" />
            <div className="min-w-0 flex-1 space-y-0.5">
                <div className="font-semibold text-fail">Not sent to Yak</div>
                {run.message && <div>{run.message}</div>}
                <div className="flex items-center gap-2 pt-2">
                    <Button variant="secondary" icon={<RefreshCw size={13} />} pending={isBusy} onClick={() => void settle(retry.url(threadId))}>
                        Retry
                    </Button>
                    {!isEmbedded && (
                        <Button variant="secondary" disabled={isBusy} onClick={() => void settle(discard.url(threadId), (body) => onEdit?.(body.text ?? ''))}>
                            Edit
                        </Button>
                    )}
                </div>
            </div>
        </div>
    );
}
