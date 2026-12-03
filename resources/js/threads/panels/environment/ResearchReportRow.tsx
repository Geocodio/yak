import { ReportThumbnail } from '@/components/threads/ReportThumbnail';
import { reportPills } from '@/components/threads/conversation/ResearchReportCard';
import type { ThreadResearchReport } from '@/types/threads';
import { OverviewRow } from './OverviewRow';
import { showCard } from './showCard';

/** The research report, openable from the sidebar, so a report far up a long thread is still one click away. */
export function ResearchReportRow({ report, onShowConversation }: { report: ThreadResearchReport; onShowConversation?: () => void }) {
    const pills = reportPills(report).slice(0, 2);

    return (
        <OverviewRow label="Report" testId="environment-research-report">
            <div className="flex w-full min-w-0 items-start gap-2.5">
                <ReportThumbnail isSmall />
                <div className="min-w-0 flex-1">
                    <span className="block leading-[1.3] font-medium">{report.title}</span>
                    {pills.length > 0 && <span className="block text-[12px] text-muted">{pills.join(' · ')}</span>}
                    <div className="mt-1 flex flex-wrap gap-x-3 gap-y-1 text-[12.5px]">
                        <a href={report.url} target="_blank" rel="noopener noreferrer" className="text-accent-text hover:underline" data-testid="environment-research-report-open">
                            Open report
                        </a>
                        <button type="button" onClick={() => showCard('[data-testid="thread-research-report"]', onShowConversation)} className="cursor-pointer text-accent-text hover:underline" data-testid="environment-research-report-show">
                            Show in thread
                        </button>
                    </div>
                </div>
            </div>
        </OverviewRow>
    );
}
