import { Skeleton } from '@geocodio/console-ui';
import { usePage } from '@inertiajs/react';
import { useEffect, useRef } from 'react';
import { RUN_KIND, useThreadRun } from '@/components/threads/actions/threadActionRuns';
import { AllowedGroup } from '@/components/threads/holds/AllowedInThread';
import type { PanelProps } from '@/threads/panels';
import { SharedFilesGroup } from '../shared-files/SharedFilesGroup';
import { FoldGroup } from './FoldGroup';
import { isWithoutRepository } from '@/threads/workspaceRepository';
import { LinksGroup } from './LinksGroup';
import { OverviewGroup } from './OverviewRow';
import { PeopleGroup } from './PeopleGroup';
import { ReviewsGroup } from './ReviewsGroup';
import { RunsOnGroup } from './RunsOnGroup';
import { SourceGroup } from './SourceGroup';
import { StatusGroup } from './StatusGroup';
import { useThreadEnvironment } from './useThreadEnvironment';
import { VideoGroup } from './VideoGroup';

/**
 * The rest of the Overview rail, in the order a person needs it: a rebuild or waiting card when there is one, pull requests
 * and links, where the request came from, the video, the files, people, and then the folded details.
 */
export function EnvironmentPanel(props: PanelProps) {
    const { thread } = props;
    const { environment, isLoading, error, reload } = useThreadEnvironment(thread);
    const isSettingUp = environment?.repositories.some((repository) => ['pending', 'cloning', 'setup'].includes(repository.setupStatus)) ?? false;
    // No thread event tells that a deployment came up.
    const isDeploying = ['pending', 'starting'].includes(environment?.deployment?.status ?? '');
    const isWaiting = isSettingUp || isDeploying;

    useEffect(() => {
        if (!isWaiting) {
            return;
        }
        const timer = window.setInterval(reload, 3000);
        return () => window.clearInterval(timer);
    }, [isWaiting, reload]);

    // These props are live and the environment is not, so a change of one fetches it again. Inertia keeps an equal prop the same object.
    const { pullRequest } = usePage<{ pullRequest?: unknown }>().props;
    const accountRun = useThreadRun(RUN_KIND.switchAccount);
    const shown = useRef({ thread, pullRequest, accountRun });

    useEffect(() => {
        if (shown.current.thread !== thread || shown.current.pullRequest !== pullRequest || shown.current.accountRun !== accountRun) {
            shown.current = { thread, pullRequest, accountRun };
            reload();
        }
    }, [thread, pullRequest, accountRun, reload]);

    if (environment === null) {
        return (
            <div data-testid="environment-panel">
                <StatusGroup {...props} />
                <OverviewGroup>
                    {isLoading ? (
                        <div className="flex flex-col gap-3" data-testid="environment-loading" aria-busy="true">
                            <Skeleton className="h-20 w-full" />
                            <Skeleton className="h-4 w-2/3" />
                            <Skeleton className="h-4 w-1/2" />
                        </div>
                    ) : (
                        <p className="text-[13px] text-muted" data-testid="environment-error" role="status">
                            {error ?? 'The environment could not be loaded.'}
                        </p>
                    )}
                </OverviewGroup>
                <ReviewsGroup thread={thread} reviews={props.reviews} />
                <VideoGroup {...props} />
                {thread.hasRepository && <SharedFilesGroup {...props} />}
                <AllowedGroup />
                <FoldGroup {...props} environment={null} />
            </div>
        );
    }

    return (
        <div data-testid="environment-panel">
            <StatusGroup {...props} />
            {!isWithoutRepository(props.thread) && <LinksGroup {...props} environment={environment} onChanged={reload} />}
            <ReviewsGroup thread={thread} reviews={props.reviews} />
            <SourceGroup {...props} environment={environment} />
            <RunsOnGroup {...props} environment={environment} />
            <VideoGroup {...props} />
            {thread.hasRepository && <SharedFilesGroup {...props} />}
            <PeopleGroup {...props} />
            <AllowedGroup />
            <FoldGroup {...props} environment={environment} />
        </div>
    );
}
