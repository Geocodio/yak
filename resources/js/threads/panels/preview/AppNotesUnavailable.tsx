import { Info } from 'lucide-react';
import { show } from '@/routes/repos/settings';
import type { ThreadAppNotes } from '@/types/threads';

const SETTING_NAME = 'Allow notes on apps with a nonce-only policy';

type Props = {
    reason: 'safari' | 'not_ready';
    appNotes: ThreadAppNotes;
    /** `bar` sits under the toolbar; `inline` sits inside a card. */
    variant?: 'bar' | 'inline';
};

/** Says why notes on the running app are not available, and names the repository setting when that is the way out. */
export function AppNotesUnavailable({ reason, appNotes, variant = 'bar' }: Props) {
    const isNamingSetting = reason === 'not_ready' && !appNotes.policyRewrite;

    return (
        <p
            className={variant === 'bar' ? 'flex shrink-0 items-start gap-2 border-b border-hair bg-panel-2 px-3 py-2 text-[12.5px] leading-[1.45] text-muted' : 'flex items-start gap-2 text-[12.5px] leading-[1.45] text-muted'}
            role="status"
            data-testid="app-notes-unavailable"
            data-reason={reason}
        >
            <Info size={14} className="mt-0.5 shrink-0" aria-hidden />
            {reason === 'safari' ? (
                <span>Notes on the running app are not available in Safari.</span>
            ) : (
                <span>
                    Notes are not available on this app. Yak&apos;s notes script did not start in it
                    {isNamingSetting ? (
                        <>
                            , most likely because the app&apos;s content security policy allows scripts only by nonce. Turn on “{SETTING_NAME}” in the repository&apos;s{' '}
                            {appNotes.repositorySlug === null ? (
                                'Previews settings'
                            ) : (
                                <a href={show.url({ repository: appNotes.repositorySlug, section: 'previews' })} target="_blank" rel="noopener noreferrer" className="text-accent-text hover:underline" data-testid="app-notes-settings-link">
                                    Previews settings
                                </a>
                            )}
                            .
                        </>
                    ) : (
                        '.'
                    )}
                </span>
            )}
        </p>
    );
}
