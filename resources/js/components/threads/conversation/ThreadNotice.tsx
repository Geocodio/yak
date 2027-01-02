import type { ThreadNotice as ThreadNoticeData } from '@/types/threads';
import { AccountProblemCard } from './AccountProblemCard';
import { GuardStopCard } from './GuardStopCard';
import { LostServerCard } from './LostServerCard';
import { MovedCard } from './MovedCard';
import { PublishHeldCard } from './PublishHeldCard';
import { RepositorySetupCard } from './RepositorySetupCard';
import { RebuildCard } from './RebuildCard';
import { WorkRescuedCard } from './WorkRescuedCard';
import { UsageLimitCard } from './UsageLimitCard';
import { WaitingCard } from './WaitingCard';

export function ThreadNotice({ notice, threadId, repo, branch, readonly = false }: { notice: ThreadNoticeData; threadId: string; repo: string; branch: string | null; readonly?: boolean }) {
    if (notice.kind === 'moved') {
        return <MovedCard notice={notice} />;
    }

    if (notice.kind === 'work_rescued') {
        return <WorkRescuedCard notice={notice} threadId={threadId} readonly={readonly} />;
    }

    if (notice.kind === 'publish_held') {
        return <PublishHeldCard notice={notice} threadId={threadId} readonly={readonly} />;
    }

    if (notice.kind === 'restoring' || notice.kind === 'restore_failed') {
        return <RebuildCard notice={notice} threadId={threadId} repo={repo} branch={branch} readonly={readonly} />;
    }

    if (notice.kind === 'server_unreachable') {
        return <LostServerCard notice={notice} threadId={threadId} readonly={readonly} />;
    }

    if (notice.kind === 'waiting_for_repository' || notice.kind === 'repository_setup_failed') {
        return <RepositorySetupCard notice={notice} threadId={threadId} />;
    }

    if (notice.kind === 'waiting_for_account' || notice.kind === 'waiting_for_sandbox') {
        return <WaitingCard notice={notice} threadId={threadId} readonly={readonly} />;
    }

    if (notice.kind === 'account_invalid' || notice.kind === 'account_expired' || notice.kind === 'credential_exposure' || notice.kind === 'push_failed' || notice.kind === 'sandbox_deleted') {
        return <AccountProblemCard notice={notice} threadId={threadId} readonly={readonly} />;
    }

    if (notice.kind === 'usage_limit') {
        return <UsageLimitCard notice={notice} threadId={threadId} readonly={readonly} />;
    }

    return <GuardStopCard notice={notice} threadId={threadId} readonly={readonly} />;
}
