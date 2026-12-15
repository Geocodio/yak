import { Button } from '@geocodio/console-ui';
import { CircleAlert, RefreshCw } from 'lucide-react';
import type { ReactNode } from 'react';

type Props = {
    /** What did not happen, e.g. "Could not open the pull request". */
    title: string;
    /** The reason from the job, in plain words. */
    message: string | null;
    onRetry?: () => void;
    isRetrying?: boolean;
    children?: ReactNode;
};

/** A failed action: a tint over the whole surface, the reason, and Retry, which repeats the same intent. */
export function JobFailure({ title, message, onRetry, isRetrying = false, children }: Props) {
    return (
        <div data-testid="job-failure" role="alert" className="flex items-start gap-3 rounded-card border border-hair bg-fail-soft px-4 py-3.5">
            <CircleAlert size={16} className="mt-0.5 shrink-0 text-fail" aria-hidden="true" />
            <div className="min-w-0 flex-1 space-y-1">
                <div className="text-[13.5px] font-semibold text-fail">{title}</div>
                {message && <div className="text-[12.5px]">{message}</div>}
                {(onRetry || children) && (
                    <div className="flex flex-wrap items-center gap-3 pt-1.5">
                        {onRetry && (
                            <Button icon={<RefreshCw size={13} />} onClick={onRetry} pending={isRetrying}>
                                Retry
                            </Button>
                        )}
                        {children}
                    </div>
                )}
            </div>
        </div>
    );
}
