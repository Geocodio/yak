import { Link } from '@inertiajs/react';
import { Button } from '@geocodio/console-ui';
import { GitPullRequest, GitPullRequestDraft } from 'lucide-react';
import { useEffect, useState } from 'react';
import { fetchJsonWithRetry } from '@/lib/fetchJsonWithRetry';
import { myPullRequests, show } from '@/routes/threads';
import { ownPullRequestLine, workOfPullRequest } from '@/threads/existingWork';
import type { OpenPullRequest, PickedWork } from '@/types/existing-work';

/**
 * The viewer's open pull requests under the prompt box. The page never waits for GitHub: the list shows up when it
 * arrives, and stays away when there is nothing to list or GitHub does not answer.
 */
export function MyPullRequests({ onContinue }: { onContinue: (work: PickedWork) => void }) {
    const [pullRequests, setPullRequests] = useState<OpenPullRequest[]>([]);

    useEffect(() => {
        const controller = new AbortController();
        fetchJsonWithRetry<{ pullRequests: OpenPullRequest[] }>(myPullRequests.url(), { signal: controller.signal, retryDelaysMs: [] })
            .then((answer) => setPullRequests(answer.pullRequests))
            .catch(() => undefined);

        return () => controller.abort();
    }, []);

    if (pullRequests.length === 0) {
        return null;
    }

    return (
        <section className="mt-6 w-full" aria-labelledby="my-pull-requests-title" data-testid="my-pull-requests">
            <h2 id="my-pull-requests-title" className="start-glow mb-2 text-[13px] font-semibold text-muted">Or continue one of your pull requests</h2>
            <ul className="divide-y divide-hair overflow-hidden rounded-xl border border-hair bg-panel">
                {pullRequests.map((pullRequest) => {
                    const Icon = pullRequest.isDraft ? GitPullRequestDraft : GitPullRequest;

                    return (
                        <li key={pullRequest.url} className="flex items-center gap-3 py-2.5 pl-3.5 pr-3">
                            <Icon size={15} className={pullRequest.isDraft ? 'shrink-0 text-muted' : 'shrink-0 text-ok'} aria-hidden="true" />
                            <div className="min-w-0 flex-1 text-[13px] leading-[1.45]">
                                <a href={pullRequest.url} target="_blank" rel="noreferrer" className="block truncate font-medium text-body hover:underline" title={pullRequest.title}>{pullRequest.title}</a>
                                <p className="truncate text-[12px] text-muted">{ownPullRequestLine(pullRequest)}</p>
                            </div>
                            {pullRequest.thread?.isVisible ? (
                                <Link href={show.url(pullRequest.thread.id)} aria-label={`Open thread of #${pullRequest.number}`}><Button variant="secondary" tabIndex={-1}>Open thread</Button></Link>
                            ) : (
                                <Button variant="secondary" onClick={() => onContinue(workOfPullRequest(pullRequest))} aria-label={`Continue #${pullRequest.number}`}>Continue</Button>
                            )}
                        </li>
                    );
                })}
            </ul>
        </section>
    );
}
