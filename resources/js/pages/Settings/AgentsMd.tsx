import { Head } from '@inertiajs/react';
import { useState, type ReactNode } from 'react';
import { AgentsMdFileCard } from '@/components/settings/agentsMd/AgentsMdFileCard';
import { AgentsMdTiles } from '@/components/settings/agentsMd/AgentsMdTiles';
import { WritingStyleCard } from '@/components/settings/agentsMd/WritingStyleCard';
import { AppLayout } from '@/layouts/AppLayout';
import { SettingsLayout } from '@/layouts/SettingsLayout';
import type { AgentsMdScope, AgentsMdSettings } from '@/types/agentsMd';
import type { PageProps } from '@/types/shared';

type Props = PageProps<{ agentsMd: AgentsMdSettings }>;

export default function AgentsMd({ agentsMd }: Props) {
    const [selected, setSelected] = useState<AgentsMdScope>('personal');

    return (
        <>
            <Head title="AGENTS.md" />

            <div className="flex flex-col gap-6">
                <AgentsMdTiles files={agentsMd} selected={selected} onSelect={setSelected} />
                {/* Both stay mounted, so a draft survives a look at the other file. */}
                <AgentsMdFileCard scope="team" file={agentsMd.team} canEdit={agentsMd.canEditTeam} maxLength={agentsMd.maxLength} isShown={selected === 'team'} />
                <AgentsMdFileCard scope="personal" file={agentsMd.personal} canEdit maxLength={agentsMd.maxLength} isShown={selected === 'personal'} />
                <WritingStyleCard saved={agentsMd.writingStyle} maxLength={agentsMd.maxLength} isShown={selected === 'personal'} />
            </div>
        </>
    );
}

AgentsMd.layout = (page: ReactNode) => <AppLayout><SettingsLayout slug="agents-md">{page}</SettingsLayout></AppLayout>;
