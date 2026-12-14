import { Badge, TextInput } from '@geocodio/console-ui';
import { CopyButton, OpenLink } from '@/components/threads/environment/LinkActions';
import type { DeploymentApp } from '@/types/deployments';

/** The apps of a preview that declares more than one, each with its address. A share link shows only right after it was minted. */
export function AppsCard({ apps }: { apps: DeploymentApp[] }) {
    return (
        <section className="rounded-card border border-hair bg-panel shadow-card" data-testid="deployment-apps">
            <div className="border-b border-hair px-4 py-2.5">
                <h2 className="text-[12px] font-semibold uppercase tracking-wide text-faint">Apps</h2>
            </div>
            <ul className="divide-y divide-hair">
                {apps.map((app) => (
                    <li key={app.name} className="flex flex-col gap-1.5 px-4 py-3" data-testid={`deployment-app-${app.name}`}>
                        <div className="flex items-center gap-2">
                            <span className="font-mono text-[12.5px] font-medium">{app.name}</span>
                            {app.isDefault && <Badge tone="info">default</Badge>}
                        </div>
                        {app.url === null ? (
                            <p className="text-[12px] text-muted">{app.needsRebuild ? 'Rebuild this preview to reach this app' : 'No address'}</p>
                        ) : (
                            <div className="flex items-center gap-1">
                                <a href={app.url} target="_blank" rel="noopener noreferrer" className="min-w-0 truncate font-mono text-[12px] text-accent-text hover:underline">
                                    {app.url}
                                </a>
                                <CopyButton text={app.url} label={`${app.name} address`} />
                                <OpenLink href={app.url} label={`${app.name} app`} />
                            </div>
                        )}
                        {app.shareUrl !== null && (
                            <div className="flex items-center gap-1">
                                <TextInput readOnly value={app.shareUrl} aria-label={`Share link of ${app.name}`} className="flex-1 font-mono" data-testid="deployment-app-share-url" />
                                <CopyButton text={app.shareUrl} label={`${app.name} share link`} />
                            </div>
                        )}
                    </li>
                ))}
            </ul>
        </section>
    );
}
