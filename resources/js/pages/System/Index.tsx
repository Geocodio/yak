import { Head } from '@inertiajs/react';
import { TelemetryEntities, TelemetryEntity, TelemetryExplore, TelemetryIssue, TelemetryPage, TelemetryTrace } from '@cboxdk/telemetry-ui';
import type { ReactNode } from 'react';
import { SystemShell, sectionUrl } from '@/components/system/SystemShell';
import { AppLayout } from '@/layouts/AppLayout';
import type { PageProps } from '@/types/shared';
import type { SystemPageProps } from '@/types/system';

/** The package page for `path`, by the package's own path scheme. */
function Body({ path }: { path: string }) {
    // The controller only passes `section/id`, with an id of plain characters.
    const [head, tail] = path.split('/');

    switch (head) {
        case 'p':
            return <TelemetryPage page={tail} />;
        case 'explore':
            return (
                <TelemetryExplore
                    signal={tail as 'requests' | 'traces' | 'logs' | 'errors'}
                    onSignalChange={(signal) => window.history.replaceState(window.history.state, '', sectionUrl(`/explore/${signal}`, window.location.search))}
                />
            );
        case 'entities':
            return <TelemetryEntities type={tail} />;
        case 'entity':
            return <TelemetryEntity type={tail} />;
        case 'traces':
            return <TelemetryTrace traceId={tail} />;
        case 'errors':
            return <TelemetryIssue group={tail} />;
        default:
            return null;
    }
}

/** cboxdk/laravel-telemetry-ui's own pages inside Yak's layout. */
export default function Index({ telemetryBase, path }: PageProps<SystemPageProps>) {
    return (
        <>
            <Head title="System" />
            <SystemShell telemetryBase={telemetryBase} pathname={`/${path}`}>
                <Body path={path} />
            </SystemShell>
        </>
    );
}

Index.layout = (page: ReactNode) => <AppLayout>{page}</AppLayout>;
