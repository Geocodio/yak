import { usePage } from '@inertiajs/react';
import { formatAgoLong, formatFullTimestamp } from '@/lib/format';
import type { SharedProps } from '@/types/shared';

/** The commit this Yak runs and when it was deployed, at the bottom of the sidebar and of the phone's drawer. */
export function VersionLine() {
    const { version } = usePage<SharedProps>().props;

    if (!version) {
        return null;
    }

    return (
        <div
            className="tnum flex shrink-0 items-baseline gap-1.5 border-t border-hair px-4 py-2 text-[11px] text-muted"
            title={version.deployedAt ? `Deployed ${formatFullTimestamp(version.deployedAt)}` : undefined}
            data-testid="sidebar-version"
        >
            <a href={version.url} target="_blank" rel="noopener noreferrer" aria-label={`Version ${version.commit} on GitHub`} className="font-mono hover:text-body hover:underline">
                {version.commit}
            </a>
            {version.deployedAt ? <span>· deployed {formatAgoLong(version.deployedAt)}</span> : null}
        </div>
    );
}
