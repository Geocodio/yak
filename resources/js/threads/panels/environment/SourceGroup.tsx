import { PersonAvatar } from '@/components/threads/environment/PersonAvatar';
import { SourceLink } from '@/components/threads/header/SourceLink';
import { LocationChip } from '@/components/threads/share/LocationChip';
import type { PanelProps } from '@/threads/panels';
import type { ThreadEnvironment } from '@/types/thread-changes';
import { OverviewGroup } from './OverviewRow';

function startedAt(iso: string): string {
    return new Date(iso).toLocaleString(undefined, { dateStyle: 'medium', timeStyle: 'short' });
}

/** Where the request came from, who started it and when, in two lines. */
export function SourceGroup({ thread, request, environment }: PanelProps & { environment: ThreadEnvironment }) {
    const starter = environment.startedBy ?? (request === undefined ? null : { name: request.starter.name, at: null });
    const hasSource = request !== undefined && !['dashboard', 'stack'].includes(request.source.key);

    if (starter === null && !hasSource) {
        return null;
    }

    // The line of an email already names who sent it.
    const isNamed = hasSource && request.source.key === 'email' && request.source.reference === null && starter?.name === request.starter.name;

    return (
        <OverviewGroup title="Where it came from" testId="overview-source">
            <div className="flex flex-col gap-1 text-[13px]">
                {hasSource && (
                    <span className="min-w-0 [&_a]:text-body [&_span]:text-body" data-testid="request-source">
                        <SourceLink source={request.source} starterName={request.starter.name} />
                    </span>
                )}
                {starter !== null && (
                    <span className="flex min-w-0 flex-wrap items-center gap-x-1.5 text-muted" data-testid="environment-started-by">
                        {!isNamed && (
                            <>
                                <PersonAvatar name={starter.name} />
                                <span className="text-body">{starter.name}</span>
                            </>
                        )}
                        {starter.at !== null && <time dateTime={starter.at} className={isNamed ? 'pl-5 text-[12.5px]' : 'text-[12.5px]'}>{startedAt(starter.at)}</time>}
                    </span>
                )}
                {thread.startedOnDevice && (
                    <span data-testid="environment-started-on">
                        <LocationChip thread={thread} />
                    </span>
                )}
            </div>
        </OverviewGroup>
    );
}
