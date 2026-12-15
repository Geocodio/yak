import { Button, ConfirmDialog, cn } from '@geocodio/console-ui';
import { useState } from 'react';
import { useRouterAction } from '@/lib/useRouterAction';
import repos from '@/routes/repos';

/** Whether Yak works on this repository, with the switch to change it. The header's Active pill links here. */
export function RepositoryStatusCard({ slug, isActive }: { slug: string; isActive: boolean }) {
    const action = useRouterAction();
    const [isConfirmingDeactivate, setIsConfirmingDeactivate] = useState(false);
    const toggleActive = () => action.run('toggle-active', 'post', repos.toggleActive.url(slug));

    return (
        <section
            id="status"
            className="mb-4 flex scroll-mt-4 flex-wrap items-center justify-between gap-x-4 gap-y-3 rounded-card border border-hair bg-panel p-5 shadow-card"
            data-testid="repository-status"
        >
            <div className="min-w-60 flex-1">
                <h3 className="flex items-center gap-2 text-[14px] font-semibold">
                    <span aria-hidden className={cn('size-2 rounded-full', isActive ? 'bg-ok' : 'bg-muted')} />
                    {isActive ? 'This repository is active' : 'This repository is inactive'}
                </h3>
                <p className="mt-0.5 text-[13px] leading-relaxed text-muted">
                    {isActive
                        ? 'Yak takes tasks, alerts and reviews for it.'
                        : 'Yak takes no tasks, alerts or reviews for it. Its settings are kept. Activate it to start again.'}
                </p>
            </div>
            <Button
                variant={isActive ? 'secondary' : 'primary'}
                pending={action.isPending('toggle-active')}
                onClick={() => (isActive ? setIsConfirmingDeactivate(true) : toggleActive())}
                data-testid="toggle-active"
            >
                {isActive ? 'Deactivate' : 'Activate'}
            </Button>
            <ConfirmDialog
                open={isConfirmingDeactivate}
                onOpenChange={setIsConfirmingDeactivate}
                title={`Deactivate ${slug}`}
                body="Yak stops taking tasks, alerts and reviews for this repository. Its settings stay."
                confirmLabel="Deactivate"
                confirmTestId="deactivate-confirm"
                onConfirm={() => {
                    toggleActive();
                    setIsConfirmingDeactivate(false);
                }}
            />
        </section>
    );
}
