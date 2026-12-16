import { Link, usePage } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import { desktopBridge } from '@/lib/desktop';
import { formatAgoLong, formatFullTimestamp } from '@/lib/format';
import { changelog } from '@/routes';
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
            {version.deployedAt ? <span>· <Link href={changelog.url()} className="hover:text-body hover:underline" data-testid="sidebar-version-changelog">deployed {formatAgoLong(version.deployedAt)}</Link></span> : null}
        </div>
    );
}

/** In the Mac app, once an update is downloaded: a line that restarts into it when the person clicks. Nothing shows in a browser. */
export function RestartToUpdate() {
    const [readyVersion, setReadyVersion] = useState<string | null>(null);

    useEffect(() => desktopBridge()?.onUpdateReady(setReadyVersion), []);

    if (readyVersion === null) {
        return null;
    }

    return (
        <button
            type="button"
            className="shrink-0 border-t border-hair px-4 py-2 text-left text-[11px] text-muted hover:text-body hover:underline"
            title={`Version ${readyVersion} is ready`}
            onClick={() => desktopBridge()?.restartToUpdate()}
            data-testid="restart-to-update"
        >
            Restart to update
        </button>
    );
}
