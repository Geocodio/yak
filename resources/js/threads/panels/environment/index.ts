import { registerOverviewSection } from '@/threads/panels';
import { ThreadProjectGroup } from '@/components/projects/thread/ThreadProjectGroup';
import { CoOwnerGroup } from './CoOwnerGroup';
import { EnvironmentPanel } from './EnvironmentPanel';
import { NoRepositoryGroups } from './NoRepositoryGroups';
import { RequestGroup } from './RequestGroup';
import { TimeGroup } from './TimeGroup';
import { WorkGroup } from './WorkGroup';

registerOverviewSection({ id: 'project', order: 3, component: ThreadProjectGroup, visible: () => true });
registerOverviewSection({ id: 'work', order: 4, component: WorkGroup, visible: () => true });
registerOverviewSection({ id: 'request', order: 5, component: RequestGroup, visible: () => true });
registerOverviewSection({ id: 'time', order: 6, component: TimeGroup, visible: () => true });
registerOverviewSection({ id: 'co-owner', order: 10, component: CoOwnerGroup, visible: (thread) => thread.hasRepository });
registerOverviewSection({ id: 'environment', order: 20, component: EnvironmentPanel, visible: (thread) => thread.hasRepository });
registerOverviewSection({ id: 'no-repository', order: 20, component: NoRepositoryGroups, visible: (thread) => !thread.hasRepository });
