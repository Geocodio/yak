import { Button, toast } from '@geocodio/console-ui';
import { Copy } from 'lucide-react';
import { useEffect, useState } from 'react';
import { fetchJsonWithRetry } from '@/lib/fetchJsonWithRetry';
import { output as outputRoute } from '@/routes/reviews/app';
import { DevServerOutput } from '@/threads/panels/preview/PreviewStateCard';
import { pollWhileVisible } from '@/threads/realtime/pollWhileVisible';
import { addOutput, NO_OUTPUT, type Output, type OutputPage } from './copyOutput';
import type { ReviewCopy, Side } from './types';
import type { ReviewApp } from './useReviewApp';

const POLL_MS = 2_000;
const BUTTON = 'h-7 max-sm:h-11';

/** The lines of the current start. Each poll asks only for what is new; what was there stays while Yak does not answer. */
function useCopyOutput(app: ReviewApp, side: Side, copy: ReviewCopy): Output | null {
    const [output, setOutput] = useState<Output | null>(null);
    const { repoSlug, number, ofPerson } = app;
    const isStarting = copy.state === 'starting';

    useEffect(() => {
        let cursor = '';
        let isAsking = false;
        let isGone = false;
        let shown = NO_OUTPUT;

        const ask = (): void => {
            if (isAsking) {
                return;
            }

            isAsking = true;
            fetchJsonWithRetry<OutputPage>(outputRoute.url({ repoSlug, number }, { query: { side, cursor } }), { headers: ofPerson, retryDelaysMs: [] })
                .then((page) => {
                    if (!isGone) {
                        cursor = page.cursor;
                        shown = addOutput(shown, page);
                        setOutput(shown);
                    }
                })
                .catch(() => undefined)
                .finally(() => (isAsking = false));
        };

        ask();
        const stop = isStarting ? pollWhileVisible(ask, { intervalMs: POLL_MS }) : undefined;

        return () => {
            isGone = true;
            stop?.();
        };
    }, [repoSlug, number, side, ofPerson, isStarting, copy.startedAt]);

    return output;
}

/** What the start of a copy prints. `empty` shows instead of the box while a start that is over has no lines. */
export function CopyOutput({ app, side, copy, empty }: { app: ReviewApp; side: Side; copy: ReviewCopy; empty?: React.ReactNode }) {
    const output = useCopyOutput(app, side, copy);
    const isStarting = copy.state === 'starting';
    const lines = output?.lines ?? [];

    if (!isStarting && lines.length === 0) {
        return empty;
    }

    const copyText = (): void => {
        navigator.clipboard.writeText(lines.map((line) => line.text).join('\n')).then(
            () => toast.success('Output copied'),
            () => toast.error('The browser did not allow it.'),
        );
    };

    return (
        <div className="mt-4 flex min-w-0 flex-col">
            <DevServerOutput
                version={output}
                label="Output of the start"
                testId="review-copy-output"
                className="mt-0 max-h-64 rounded-t-none bg-panel-2"
                toolbar={(isFollowing, follow) => (
                    <div className="flex items-center gap-2 rounded-t-chip border border-b-0 border-hair bg-panel-2 py-1 pr-1 pl-2.5">
                        <span className="mr-auto text-[12px] font-semibold text-body">{copy.state === 'failed' ? 'Last output' : 'Output'}</span>
                        {!isFollowing && <Button variant="secondary" className={BUTTON} onClick={follow}>Go to the end</Button>}
                        <Button variant="secondary" className={BUTTON} disabled={lines.length === 0} onClick={copyText}>
                            <Copy size={12} aria-hidden />
                            Copy
                        </Button>
                    </div>
                )}
            >
                {output?.isCut === true && 'Only the last part is shown.\n'}
                {lines.length === 0 && (output === null ? 'Loading the output' : 'Nothing yet. The first lines show here.')}
                {lines.map((line) => (
                    <span key={line.id} className={line.isCommand ? 'font-semibold text-body' : undefined}>{`${line.text}\n`}</span>
                ))}
            </DevServerOutput>
        </div>
    );
}
