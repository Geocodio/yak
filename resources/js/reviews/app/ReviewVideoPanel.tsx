import { Button } from '@geocodio/console-ui';
import { AlertTriangle, Video } from 'lucide-react';
import { SandboxWait } from '@/components/terrain/SandboxWait';
import { PreviewCard } from '@/threads/panels/preview/PreviewStateCard';
import { videoSteps } from './appRules';
import type { ReviewApp } from './useReviewApp';

/** The "Video" place of a pull request without a walkthrough: record one, follow the recording, watch it. */
export function ReviewVideoPanel({ app }: { app: ReviewApp }) {
    const video = app.state?.video;

    if (video === undefined) {
        return app.load === 'failed'
            ? <PreviewCard testId="review-video-unknown" icon={<AlertTriangle size={16} />} title="Yak could not look for a video" subtitle={app.error ?? undefined}><div><Button variant="secondary" onClick={app.openCopy}>Try again</Button></div></PreviewCard>
            : <SandboxWait testId="review-video-loading" title="Looking for a video" subtitle="You can read the issue and the code now." />;
    }

    const cases = app.state!.cases.filter((row) => !row.isOwn).length;
    const copy = app.state!.copies.head;
    const canRecord = app.isOnline && app.state!.isEnabled && copy !== null && copy.code !== 'refused' && copy.code !== 'closed';
    const blocked = copy !== null && (copy.code === 'refused' || copy.code === 'closed') ? copy.reason : null;
    const error = app.error !== null && <p className="text-[12.5px] break-words text-fail" role="alert">{app.error}</p>;

    switch (video.state) {
        case 'recording':
            return <SandboxWait testId="review-video-recording" title="Yak records a video" subtitle="It shows here when it is ready. You can leave this page." steps={videoSteps(video)} since={video.startedAt === null ? null : video.startedAt * 1000} />;
        case 'ready':
            return (
                <div className="flex min-h-0 flex-1 flex-col gap-2 overflow-auto p-4" data-testid="review-video-recorded">
                    <video controls playsInline preload="metadata" src={video.url ?? undefined} poster={video.posterUrl ?? undefined} aria-label="Video of this pull request" className="aspect-video w-full rounded-card border border-hair bg-black" />
                    <p className="text-[12.5px] text-muted">Yak recorded this from the branch. It shows only in Yak.</p>
                    <div><Button variant="secondary" className="h-7" pending={app.pending === 'record'} disabled={!canRecord} onClick={app.record}>Record it again</Button></div>
                    {error}
                </div>
            );
        case 'failed':
            return (
                <PreviewCard testId="review-video-failed" icon={<AlertTriangle size={16} className="text-fail" />} title="Yak could not record the video" subtitle={video.error ?? undefined}>
                    {error}
                    <div><Button variant="primary" pending={app.pending === 'record'} disabled={!canRecord} onClick={app.record}>Try again</Button></div>
                </PreviewCard>
            );
        case 'none':
            return (
                <PreviewCard testId="review-video-none" icon={<Video size={16} />} title="No video yet" subtitle={`This pull request has no walkthrough. Yak can film ${cases > 1 ? `the ${cases} cases` : 'the change'} from this branch. The video shows only in Yak. The pull request on GitHub does not change.`}>
                    {error}
                    {blocked !== null && <p className="text-[12.5px] break-words text-body">{blocked}</p>}
                    <div><Button variant="primary" pending={app.pending === 'record'} disabled={!canRecord} onClick={app.record}>Record a video</Button></div>
                </PreviewCard>
            );
    }
}
