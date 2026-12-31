import { Button } from '@geocodio/console-ui';
import { RefreshCw } from 'lucide-react';
import { clockTime } from '@/lib/format';
import { useRouterAction } from '@/lib/useRouterAction';
import { retry } from '@/routes/projects/linear';

/** Linear does not answer: what that means for the threads, and a way to ask again. */
export function LinearDown({ since }: { since: string }) {
    const { run, isPending } = useRouterAction();

    return (
        <div role="status" className="grid justify-items-start gap-2 text-[13px] leading-[1.5] text-muted" data-testid="linear-down">
            <p className="m-0"><strong className="font-semibold text-body">Linear has not answered since {clockTime(since)}.</strong> Threads stay where they are. Yak catches up by itself.</p>
            <Button variant="secondary" icon={<RefreshCw size={13} aria-hidden />} pending={isPending('retry')} onClick={() => run('retry', 'post', retry.url())} className="max-sm:h-11">Try again</Button>
        </div>
    );
}
