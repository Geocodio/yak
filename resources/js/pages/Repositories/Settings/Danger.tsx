import type { ReactNode } from 'react';
import { DangerZone } from '@/components/repositories/DangerZone';
import { SectionIntro } from '@/components/repositories/settings/SettingsCard';
import { AppLayout } from '@/layouts/AppLayout';
import { RepositorySettingsLayout } from '@/layouts/RepositorySettingsLayout';
import { useRouterAction } from '@/lib/useRouterAction';
import { useRetained } from '@/lib/useRetained';
import repos from '@/routes/repos';
import type { PageProps } from '@/types/shared';
import type { YakConfig } from '@/types/repositories';
import type { RepositorySettingsHeader } from '@/types/repositorySettings';

type Props = PageProps<{
    header: RepositorySettingsHeader;
    repository: { slug: string; name: string; isActive: boolean };
    canDelete: boolean;
    deleteBlockedReason: string | null;
    yakConfig?: YakConfig;
}>;

export default function Danger({ header, repository, canDelete, deleteBlockedReason, yakConfig: loadedYakConfig }: Props) {
    const yakConfig = useRetained(`yak-config:${header.slug}`, loadedYakConfig);
    const action = useRouterAction();

    return (
        <RepositorySettingsLayout header={header} yakConfig={yakConfig} active="danger">
            <SectionIntro title="Danger zone" />
            <DangerZone
                slug={repository.slug}
                canDelete={canDelete}
                deleteBlockedReason={deleteBlockedReason}
                processing={action.isPending('delete')}
                onDelete={() => action.run('delete', 'delete', repos.destroy.url(repository.slug))}
            />
        </RepositorySettingsLayout>
    );
}

Danger.layout = (page: ReactNode) => <AppLayout>{page}</AppLayout>;
