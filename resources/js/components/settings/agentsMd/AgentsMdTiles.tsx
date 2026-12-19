import { Link } from '@inertiajs/react';
import { cn } from '@geocodio/console-ui';
import { ArrowUpRight, BookMarked, ChevronRight, User, Users } from 'lucide-react';
import { lineCount } from '@/lib/agentsMd';
import { repos } from '@/routes';
import type { AgentsMdScope, AgentsMdSettings, WritingStyleChoice, WritingStyleSettings } from '@/types/agentsMd';

const TILE = 'flex min-w-0 flex-col gap-0.5 rounded-card border px-3.5 py-3 text-left text-[12.5px] sm:flex-1';
const NAME = 'flex items-center gap-2 text-[13px] font-semibold';

const BUILT_IN_NAMES: Record<WritingStyleChoice, string | null> = { default: null, concise: 'Concise', explanatory: 'Explanatory', learning: 'Learning', custom: null };

/** The name of the saved writing style, or null for the default one. */
const styleName = (saved: WritingStyleSettings): string | null => (saved.style === 'custom' ? saved.name || null : BUILT_IN_NAMES[saved.style]);

const Arrow = () => <ChevronRight size={16} aria-hidden className="shrink-0 rotate-90 self-center text-muted sm:rotate-0" />;

/** The three files Yak reads, in the order in which a later one wins. Two open here; the third belongs to each repository. */
export function AgentsMdTiles({ files, selected, onSelect }: { files: AgentsMdSettings; selected: AgentsMdScope; onSelect: (scope: AgentsMdScope) => void }) {
    const tile = (scope: AgentsMdScope, name: string, where: string, Icon: typeof User) => (
        <button
            type="button"
            aria-pressed={selected === scope}
            onClick={() => onSelect(scope)}
            className={cn(TILE, 'cursor-pointer bg-panel shadow-card', selected === scope ? 'border-accent ring-1 ring-accent' : 'border-hair hover:border-hair-strong')}
            data-testid={`agents-md-tile-${scope}`}
        >
            <span className={NAME}><Icon size={15} aria-hidden /> {name}</span>
            <span>{where}</span>
            <span className="text-[12px] text-muted">{lineCount(files[scope].text)}{scope === 'personal' && styleName(files.writingStyle) !== null && ` · writing style: ${styleName(files.writingStyle)}`}</span>
        </button>
    );

    return (
        <section aria-label="The files Yak reads" className="flex flex-col gap-2.5">
            <div className="flex flex-col gap-1.5 sm:flex-row sm:gap-2">
                {tile('team', 'Team', 'Every thread', Users)}
                <Arrow />
                {tile('personal', 'You', 'Threads you start', User)}
                <Arrow />
                <Link href={repos.url()} className={cn(TILE, 'border-dashed border-hair-strong hover:bg-panel')}>
                    <span className={NAME}><BookMarked size={15} aria-hidden /> Repository <ArrowUpRight size={13} aria-hidden className="ml-auto text-muted" /></span>
                    <span>Threads in that repository</span>
                    <span className="text-[12px] text-muted">Set per repository</span>
                </Link>
            </div>
            <p className="text-[12.5px] text-muted">Yak reads all three together. If two rules disagree, the repository wins over yours, and yours wins over the team's.</p>
        </section>
    );
}
