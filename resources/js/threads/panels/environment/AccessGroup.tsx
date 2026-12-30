import { CopyButton } from '@/components/threads/environment/LinkActions';
import { sshKeys } from '@/routes/settings';
import type { PanelProps } from '@/threads/panels';
import type { ThreadEnvironment } from '@/types/thread-changes';
import { OverviewGroup, OverviewList, OverviewRow, RowNote } from './OverviewRow';

/** How to get into the sandbox: the terminal command. */
export function AccessGroup({ thread, environment }: PanelProps & { environment: ThreadEnvironment }) {
    const command = `yak ssh ${thread.id}`;

    return (
        <OverviewGroup title="Access" testId="overview-access">
            <OverviewList>
                <OverviewRow label="Terminal" testId="environment-terminal">
                    <code className="min-w-0 flex-1 truncate font-mono text-[12px]">{command}</code>
                    <CopyButton text={command} label="SSH command" testId="copy-address" />
                    <RowNote>
                        From your computer, with your GitHub keys.{' '}
                        <a href={sshKeys().url} className="text-accent-text hover:underline" data-testid="environment-ssh-link">
                            Set up SSH
                        </a>
                    </RowNote>
                </OverviewRow>
            </OverviewList>

            {environment.notUploadedDirectories.length > 0 && (
                <section className="mt-4 border-t border-hair pt-3" data-testid="environment-not-uploaded">
                    <h4 className="mb-1 text-[12px] text-muted">Not uploaded from your computer</h4>
                    <ul className="flex flex-col gap-1">
                        {environment.notUploadedDirectories.map((directory) => (
                            <li key={directory}>
                                <code className="font-mono text-[12px] text-body">{directory}</code>
                            </li>
                        ))}
                    </ul>
                </section>
            )}
        </OverviewGroup>
    );
}
