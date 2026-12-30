import { router } from '@inertiajs/react';
import { Button } from '@geocodio/console-ui';
import { AlertTriangle, FileQuestion, Lock, PowerOff, Trash2, WifiOff } from 'lucide-react';
import type { ReactNode } from 'react';
import { useNow } from '@/components/activity/Elapsed';
import { SandboxWait, StepList } from '@/components/terrain/SandboxWait';
import { PreviewCard } from '@/threads/panels/preview/PreviewStateCard';
import { copySteps, USUAL_START_MS, wasChangedByHand } from './appRules';
import { CopyOutput } from './CopyOutput';
import type { ReviewCopy } from './types';
import type { ReviewApp } from './useReviewApp';

const LATER = 'You can read the issue and the code now.';
const RESTART_ENDS = 'That ends your open shells and starts with clean data, so what you changed in the terminal goes away.';

/** What the App and Terminal places show while the copy does not run. */
export function CopyState({ app, copy, isBase = false, isCompact = false, subtitle = LATER }: { app: ReviewApp; copy: ReviewCopy | null; isBase?: boolean; isCompact?: boolean; subtitle?: string }) {
    const fix = async (): Promise<void> => {
        const url = await app.askForFix();

        if (url !== null) {
            router.visit(url);
        }
    };
    const now = useNow(1_000);
    const again = <Button variant="secondary" className="max-sm:h-11" pending={app.pending === 'restart'} disabled={!app.isOnline} onClick={app.restart}>Try again</Button>;

    if (copy === null) {
        return (
            <PreviewCard testId="review-copy-gone" icon={<Trash2 size={16} />} title="Your copy was removed" subtitle="Yak removes a copy that nobody uses. A new one has the same cases.">
                <div><Button variant="primary" pending={app.pending === 'open'} onClick={() => app.openCopy()}>Start a new copy</Button></div>
            </PreviewCard>
        );
    }

    if (copy.state === 'waiting') {
        return <SandboxWait testId="review-copy-waiting" title="Every place for a running copy is taken" subtitle={`Your copy starts by itself when a place is free. ${subtitle}`} />;
    }

    const side = isBase ? 'base' : 'head';

    if (copy.state !== 'failed') {
        const isSlow = copy.startedAt !== null && now - copy.startedAt * 1000 > USUAL_START_MS;
        const what = isBase ? 'The app before this change' : 'Your copy';
        const title = isSlow ? `${what} is still building` : !isBase && copy.steps[0]?.label === 'Wake the sandbox' ? 'Your copy wakes up' : `${what} is starting`;
        const waitText = !app.isOnline ? 'You are offline. It goes on, and this page catches up when you are back.' : isSlow ? 'Yak waits until the build is done. You can read the code, or leave this page.' : subtitle;

        return (
            <SandboxWait testId="review-copy-starting" isWide title={title} subtitle={waitText} steps={copySteps(copy)} since={copy.stepSince === null ? null : copy.stepSince * 1000}>
                {copy.limitNote !== null && <p className="mt-3 text-[12.5px] text-muted">{copy.limitNote}</p>}
                <CopyOutput key={side} app={app} side={side} copy={copy} />
            </SandboxWait>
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
        default: {
            const isTooSlow = copy.code === 'too_slow';
            const isBuild = copy.step === 'build';
            const what = isBase ? 'The app before this change' : 'The app';
            const title = isTooSlow ? 'Yak stopped waiting' : isBuild && !isBase ? 'This branch does not build' : `${what} did not start`;
            const subtitle = copy.note ?? (isBuild ? 'A command of this branch failed. You can still read the code and the issue.' : 'You can still read the code and the issue.');

            return (
                <PreviewCard testId="review-copy-failed" isWide isCompact={isCompact} icon={<AlertTriangle size={16} className="text-fail" />} title={title} subtitle={subtitle}>
                    <div className="min-w-0 [&>ol]:mt-0">
                        <StepList steps={copySteps(copy)} />
                        {copy.limitNote !== null && <p className="mt-3 text-[12.5px] text-muted">{copy.limitNote}</p>}
                        <CopyOutput key={side} app={app} side={side} copy={copy} />
                        {copy.note === null && copy.reason !== null && <pre className="mt-4 max-h-48 overflow-auto rounded-chip border border-hair bg-panel-2 px-2.5 py-2 font-mono text-[12px] leading-5 break-words whitespace-pre-wrap text-body" tabIndex={0}>{copy.reason}</pre>}
                    </div>
                    <div className="flex flex-wrap gap-2">
                        {!isBase && <Button variant="primary" className="max-sm:h-11" pending={app.pending === 'fix'} disabled={!app.isOnline} onClick={() => void fix()}>{isTooSlow ? 'Ask Yak to make it faster' : 'Ask Yak to fix my copy'}</Button>}
                        {again}
                    </div>
                    {wasChangedByHand(app.state) && <p className="text-[12.5px] text-muted" data-testid="review-restart-warning">{RESTART_ENDS}</p>}
                </PreviewCard>
            );
        }
    }
}

export function CannotRun() {
    return <PreviewCard testId="review-cannot-run" icon={<PowerOff size={16} />} title="Yak cannot run the app" subtitle="Previews are not set up on this Yak. You can read and review the code as usual." />;
}

/** The page has no copy to show: it still asks for one, it got no answer, or this Yak runs no copies. */
export function AppNotOpen({ app }: { app: ReviewApp }) {
    if (app.load === 'failed') {
        return (
            <div className="flex min-h-0 flex-1 flex-col items-center justify-center gap-3 p-6 text-center" role="alert" data-testid="review-app-failed">
                <p className="text-[13.5px] text-body">Yak could not open your copy.</p>
                <p className="max-w-sm text-[12.5px] text-muted">{app.isOnline ? app.error : 'You are offline.'}</p>
                <Button variant="secondary" disabled={!app.isOnline} onClick={() => app.openCopy()}>Try again</Button>
            </div>
        );
    }

    return app.state === null ? <SandboxWait testId="review-app-loading" title="Opening your copy" subtitle={LATER} /> : <CannotRun />;
}

export function Line({ icon, children }: { icon?: ReactNode; children: ReactNode }) {
    return <p className="flex shrink-0 items-center gap-2 border-b border-hair bg-panel px-3 py-2 text-[12.5px] text-body" role="alert">{icon}{children}</p>;
}

export function OfflineLine({ children }: { children: ReactNode }) {
    return <Line icon={<WifiOff size={13} aria-hidden />}>{children}</Line>;
}

/** The update starts the copy over, so a person with a terminal reads first what goes away. */
export function NewCommits({ app, onUpdate }: { app: ReviewApp; onUpdate?: () => void }) {
    if (app.state?.copies.head?.hasNewCommits !== true) {
        return null;
    }

    return (
        <div className="flex shrink-0 flex-wrap items-center gap-2 border-b border-hair bg-info-soft px-3 py-2 text-[12.5px] text-body" role="status" data-testid="review-copy-new-commits">
            <span className="min-w-48 flex-1">This pull request has new commits. Your copy still runs the old ones.{wasChangedByHand(app.state) && ` Update it when you are ready. ${RESTART_ENDS}`}</span>
            <Button variant="secondary" className="h-7" pending={app.pending === 'restart'} disabled={!app.isOnline} onClick={() => { onUpdate?.(); app.restart(); }}>Update my copy</Button>
        </div>
    );
}
