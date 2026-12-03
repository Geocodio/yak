import { Badge } from '@geocodio/console-ui';
import { useEffect, useRef, useState } from 'react';
import { ReportThumbnail } from '@/components/threads/ReportThumbnail';
import type { ThreadResearchReport } from '@/types/threads';

/** The pills of a report: its figures as "7 clients", then the reading time. */
export function reportPills(report: ThreadResearchReport): string[] {
    return [...report.figures.map((figure) => `${figure.value} ${figure.label.toLowerCase()}`), ...(report.readingTime === null ? [] : [report.readingTime])];
}

/** The research report where its run ended: a page thumbnail, the bottom line and the key figures, with the report one click away. */
export function ResearchReportCard({ report }: { report: ThreadResearchReport }) {
    const [isCopied, setIsCopied] = useState(false);
    const timer = useRef<number | undefined>(undefined);
    const pills = reportPills(report);
    const writtenAt = new Date(report.writtenAt).toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' });

    useEffect(() => () => window.clearTimeout(timer.current), []);

    const copyLink = () => {
        void navigator.clipboard.writeText(new URL(report.url, window.location.origin).href).then(() => {
            setIsCopied(true);
            window.clearTimeout(timer.current);
            timer.current = window.setTimeout(() => setIsCopied(false), 1500);
        }, () => undefined);
    };

    return (
        <div className="flex gap-3" data-testid="thread-research-report">
            <div className="mt-0.5 flex h-6 w-6 shrink-0 items-center justify-center rounded-pill bg-accent-soft text-[11px] font-medium text-accent-text">C</div>
            <div className="min-w-0 flex-1">
                <div className="text-[12px] font-medium text-body">Research report</div>
                <div className="mt-2 overflow-hidden rounded-[10px] border border-hair bg-panel">
                    <div className="grid gap-4 p-3.5 sm:grid-cols-[132px_minmax(0,1fr)]">
                        <a href={report.url} target="_blank" rel="noopener noreferrer" aria-label="Open the report" tabIndex={-1} className="hidden hover:opacity-90 sm:block" data-testid="research-report-thumbnail">
                            <ReportThumbnail />
                        </a>
                        <div className="min-w-0">
                            <p className="m-0 text-[15px] leading-[1.3] font-semibold text-body" data-testid="research-report-title">{report.title}</p>
                            {report.summary !== null && <p className="mt-1 mb-2.5 text-[13.5px] text-muted" data-testid="research-report-summary">{report.summary}</p>}
                            {pills.length > 0 && (
                                <div className="mb-3 flex flex-wrap gap-1.5" data-testid="research-report-pills">
                                    {pills.map((pill) => (
                                        <Badge key={pill} tone="neutral">{pill}</Badge>
                                    ))}
                                </div>
                            )}
                            <div className="flex flex-wrap gap-2">
                                <a href={report.url} target="_blank" rel="noopener noreferrer" className="inline-flex min-h-9 items-center justify-center rounded-control bg-accent px-3.5 text-[13px] font-medium text-accent-ink no-underline shadow-card hover:opacity-90" data-testid="research-report-open">
                                    Open report
                                </a>
                                <button type="button" onClick={copyLink} className="inline-flex min-h-9 cursor-pointer items-center justify-center rounded-control border border-hair-strong bg-panel px-3.5 text-[13px] font-medium text-body shadow-card hover:bg-panel-2" data-testid="research-report-copy">
                                    {isCopied ? 'Link copied' : 'Copy link'}
                                </button>
                            </div>
                        </div>
                    </div>
                    <div className="flex flex-wrap gap-x-3.5 gap-y-1 border-t border-hair bg-panel-2 px-3.5 py-2 text-[12px] text-muted">
                        <span>Written {writtenAt}</span>
                    </div>
                </div>
            </div>
        </div>
    );
}
