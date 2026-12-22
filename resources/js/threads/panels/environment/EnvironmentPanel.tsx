import { Skeleton } from '@geocodio/console-ui';
import { useEffect, useRef } from 'react';
import { AllowedGroup } from '@/components/threads/holds/AllowedInThread';
import type { PanelProps } from '@/threads/panels';
import { SharedFilesGroup } from '../shared-files/SharedFilesGroup';
import { FoldGroup } from './FoldGroup';
import { isWithoutRepository } from '@/threads/workspaceRepository';
import { LinksGroup } from './LinksGroup';
import { OverviewGroup } from './OverviewRow';
import { PeopleGroup } from './PeopleGroup';
import { ReviewsGroup } from './ReviewsGroup';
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

    useEffect(() => {
        if (!isSettingUp) {
            return;
        }
        const timer = window.setInterval(reload, 3000);
        return () => window.clearInterval(timer);
    }, [isSettingUp, reload]);

    // The thread is live and the environment is not, so a change of what both of them show fetches it again.
    const threadState = JSON.stringify([thread.id, thread.sandboxState, thread.runnerState, thread.branch, thread.repositories, thread.pullRequestCount]);
    const shownThreadState = useRef(threadState);

    useEffect(() => {
        if (shownThreadState.current !== threadState) {
            shownThreadState.current = threadState;
            reload();
        }
    }, [threadState, reload]);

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
            <VideoGroup {...props} />
            {thread.hasRepository && <SharedFilesGroup {...props} />}
            <PeopleGroup {...props} />
            <AllowedGroup />
            <FoldGroup {...props} environment={environment} />
        </div>
    );
}
