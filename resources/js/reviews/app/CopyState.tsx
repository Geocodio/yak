import { router } from '@inertiajs/react';
import { Button } from '@geocodio/console-ui';
import { AlertTriangle, FileQuestion, Lock, PowerOff, Trash2 } from 'lucide-react';
import { SandboxWait } from '@/components/terrain/SandboxWait';
import { PreviewCard } from '@/threads/panels/preview/PreviewStateCard';
import { copySteps } from './appRules';
import type { ReviewCopy } from './types';
import type { ReviewApp } from './useReviewApp';

const LATER = 'You can read the issue and the code now.';

/** What the App place shows while the copy does not run. */
export function CopyState({ app, copy, isBase = false, isCompact = false }: { app: ReviewApp; copy: ReviewCopy | null; isBase?: boolean; isCompact?: boolean }) {
    const fix = async (): Promise<void> => {
        const url = await app.askForFix();

        if (url !== null) {
            router.visit(url);
        }
    };
    const again = <Button variant="secondary" pending={app.pending === 'restart'} disabled={!app.isOnline} onClick={app.restart}>Try again</Button>;

    if (copy === null) {
        return (
            <PreviewCard testId="review-copy-gone" icon={<Trash2 size={16} />} title="Your copy was removed" subtitle="Yak removes a copy that nobody uses. A new one has the same cases.">
                <div><Button variant="primary" pending={app.pending === 'open'} onClick={app.openCopy}>Start a new copy</Button></div>
            </PreviewCard>
        );
    }

    if (copy.state === 'waiting') {
        return <SandboxWait testId="review-copy-waiting" title="Every place for a running copy is taken" subtitle={`Your copy starts by itself when a place is free. ${LATER}`} />;
    }

    if (copy.state !== 'failed') {
        const isWaking = copy.sha !== null;

        return (
            <SandboxWait testId="review-copy-starting" title={isBase ? 'The app before this change is starting' : isWaking ? 'Your copy wakes up' : 'Your copy is starting'} subtitle={LATER} steps={copySteps(copy, isWaking)} since={copy.startedAt === null ? null : copy.startedAt * 1000} />
        );
    }

    switch (copy.code) {
        case 'no_recipe':
            return (
                <PreviewCard testId="review-copy-no-recipe" isCompact={isCompact} icon={<FileQuestion size={16} />} title="Yak does not know how to run this app" subtitle="This repository has no .yak/preview.yml. The file says which command starts the app, on which port, and which path answers when it is ready.">
                    <div className="flex flex-wrap gap-2">
                        <Button variant="primary" pending={app.pending === 'fix'} disabled={!app.isOnline} onClick={() => void fix()}>Ask Yak to add it</Button>
                        {again}
                    </div>
                </PreviewCard>
            );
        case 'refused':
        case 'closed':
            return <PreviewCard testId="review-copy-refused" isCompact={isCompact} icon={<Lock size={16} />} title={copy.code === 'closed' ? 'This pull request is closed' : 'Yak does not run this pull request'} subtitle={copy.reason ?? undefined} />;
        default:
            return (
                <PreviewCard testId="review-copy-failed" isCompact={isCompact} icon={<AlertTriangle size={16} className="text-fail" />} title={isBase ? 'The app before this change did not start' : 'The app did not start'} subtitle="You can still read the code and the issue.">
                    {copy.reason !== null && <pre className="max-h-48 overflow-auto rounded-chip border border-hair bg-panel-2 px-2.5 py-2 font-mono text-[12px] leading-5 break-words whitespace-pre-wrap text-body" tabIndex={0}>{copy.reason}</pre>}
                    <div className="flex flex-wrap gap-2">
                        {!isBase && <Button variant="primary" pending={app.pending === 'fix'} disabled={!app.isOnline} onClick={() => void fix()}>Ask Yak to fix my copy</Button>}
                        {again}
                    </div>
                </PreviewCard>
            );
    }
}

export function CannotRun() {
    return <PreviewCard testId="review-cannot-run" icon={<PowerOff size={16} />} title="Yak cannot run the app" subtitle="Previews are not set up on this Yak. You can read and review the code as usual." />;
}
