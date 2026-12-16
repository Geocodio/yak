import { Link } from '@inertiajs/react';
import { Button } from '@geocodio/console-ui';
import { ChevronRight, ExternalLink } from 'lucide-react';
import { PublicRepoBadge } from '@/components/repositories/PublicRepoBadge';
import { levelColor } from '@/components/approvals/levels';
import type { RepositorySettingsHeader } from '@/types/repositorySettings';

const NEUTRAL_PILL = 'bg-panel-2 text-muted';

/** A header pill that opens the settings where its value is changed. */
function Pill({ href, className, style, testId, children }: { href: string; className: string; style?: React.CSSProperties; testId: string; children: React.ReactNode }) {
    return (
        <Link href={href} data-testid={testId} style={style} className={`inline-flex items-center gap-1 rounded-full py-0.5 pl-2.5 pr-2 text-[12px] font-medium hover:opacity-80 ${className}`}>
            {children}
            <ChevronRight size={11} aria-hidden className="opacity-60" />
        </Link>
    );
}

export function defconLabel({ level, mode }: RepositorySettingsHeader['approval']): string {
    const words = level === 1 || mode === 'off' ? 'review only' : mode === 'enforce' ? 'armed' : 'shadow';

    return `DEFCON ${level} · ${words}`;
}

/** The page title and the GitHub button. The pills follow in `SettingsPills`. */
export function SettingsTitle({ header }: { header: RepositorySettingsHeader }) {
    return (
        <div className="mb-3 flex flex-wrap items-center justify-between gap-x-3 gap-y-2" data-testid="settings-header">
            <h1 className="flex min-w-0 flex-wrap items-center gap-x-2.5 gap-y-1 text-[20px] font-semibold tracking-tight">
                <span className="[overflow-wrap:anywhere]">{header.slug}</span>
                {header.isPublic && !header.isVisibilityUnknown && <PublicRepoBadge />}
            </h1>
            {header.githubUrl && (
                <a href={header.githubUrl} target="_blank" rel="noopener noreferrer">
                    <Button icon={<ExternalLink size={13} />}>View on GitHub</Button>
                </a>
            )}
        </div>
    );
}

export function SettingsPills({ header }: { header: RepositorySettingsHeader }) {
    const sectionUrl = (slug: string): string => header.sections.find((section) => section.slug === slug)?.url ?? '#';

    return (
        <div className="mb-4 flex flex-wrap items-center gap-x-3 gap-y-2" data-testid="settings-pills">
            <Pill href={`${sectionUrl('general')}#status`} testId="header-status" className={header.isActive ? 'bg-ok-soft text-ok' : NEUTRAL_PILL}>
                {header.isActive ? 'Active' : 'Inactive'}
            </Pill>
            <Pill href={sectionUrl('review')} testId="header-review" className={NEUTRAL_PILL}>
                PR review {header.prReviewEnabled ? 'on' : 'off'}
            </Pill>
            <Pill
                href={sectionUrl('approvals')}
                testId="header-defcon"
                className="font-mono"
                style={{ background: levelColor(header.approval.level, 'tint'), color: levelColor(header.approval.level, 'text') }}
            >
                {defconLabel(header.approval)}
            </Pill>
            <Pill href={sectionUrl('previews')} testId="header-previews" className={NEUTRAL_PILL}>
                Previews {header.deploymentsEnabled ? 'on' : 'off'}
            </Pill>
        </div>
    );
}
