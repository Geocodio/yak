import { Head } from '@inertiajs/react';
import { ExternalLink } from 'lucide-react';
import type { ReactNode, SyntheticEvent } from 'react';
import { AppLayout } from '@/layouts/AppLayout';
import type { PageProps } from '@/types/shared';
import type { WalkthroughPageData } from '@/types/walkthroughs';

type Props = PageProps<WalkthroughPageData>;

/** The `?t=` start position in seconds, or null when it is absent or not a non-negative number. */
function startSeconds(): number | null {
    const raw = new URLSearchParams(window.location.search).get('t');
    const seconds = raw === null || raw.trim() === '' ? Number.NaN : Number(raw);

    return Number.isFinite(seconds) && seconds >= 0 ? seconds : null;
}

export default function Show({ title, videoUrl, posterUrl, pullRequestUrl, durationLabel }: Props) {
    const seekToStart = (event: SyntheticEvent<HTMLVideoElement>) => {
        const seconds = startSeconds();

        if (seconds !== null) {
            event.currentTarget.currentTime = seconds;
        }
    };

    return (
        <>
            <Head title={`Walkthrough: ${title}`} />
            <div className="min-h-0 flex-1 overflow-auto p-4 sm:p-5">
                <h1 className="max-w-prose break-words text-[20px] font-semibold tracking-tight text-body">{title}</h1>
                <video
                    controls
                    playsInline
                    preload="metadata"
                    poster={posterUrl ?? undefined}
                    src={videoUrl}
                    onLoadedMetadata={seekToStart}
                    data-testid="walkthrough-video"
                    className="mt-3 aspect-video w-full max-w-4xl rounded-2xl border border-hair bg-black"
                />
                <div className="mt-4 flex items-center gap-3 text-[13px]">
                    {pullRequestUrl !== null && (
                        <a
                            href={pullRequestUrl}
                            target="_blank"
                            rel="noreferrer"
                            data-testid="walkthrough-pr-link"
                            className="inline-flex items-center gap-1.5 text-accent-text hover:underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-accent"
                        >
                            <ExternalLink size={14} />
                            Open the pull request
                        </a>
                    )}
                    {durationLabel !== null && <span className="text-muted">{durationLabel}</span>}
                </div>
            </div>
        </>
    );
}

Show.layout = (page: ReactNode) => <AppLayout>{page}</AppLayout>;
