import { Button, Toggle } from '@geocodio/console-ui';
import { History, Play } from 'lucide-react';
import type { AutomationBoardProps } from '@/types/automationBoard';
import { sentenceParts, type NeedsYou } from './boardModel.ts';
import { Chip } from './parts';

type Props = Pick<AutomationBoardProps, 'automation' | 'guardrails'> & {
    needs: NeedsYou;
    onToggle: (on: boolean) => void;
    isToggling: boolean;
    onTry: () => void;
    isTrying: boolean;
    onVersions: () => void;
};

/** The name, its on/off switch, the card as one sentence, and the three things a person does from here: look at versions, try it, answer. */
export function BoardHeader({ automation, guardrails, needs, onToggle, isToggling, onTry, isTrying, onVersions }: Props) {
    const canTry = automation.canEdit && automation.builtIn === null && !automation.isDraft;

    return (
        <div className="flex flex-wrap items-start justify-between gap-x-4 gap-y-3 border-b border-hair px-4 pb-3.5 pt-4 sm:px-5" data-testid="board-header">
            <div className="min-w-0 flex-1 basis-80">
                <h1 className="flex flex-wrap items-center gap-x-2.5 gap-y-1 text-[19px] font-semibold tracking-[-0.015em]">
                    <Toggle label={`${automation.name} is ${automation.isActive ? 'on' : 'off'}`} checked={automation.isActive} disabled={!automation.canEdit || isToggling} onCheckedChange={onToggle} data-testid="automation-switch" />
                    <span className="min-w-0 break-words">{automation.name}</span>
                    {automation.builtIn !== null && <Chip tone="brand">Built in</Chip>}
                    {automation.isPrivate && <Chip tone="mute">Only me</Chip>}
                    {automation.isDraft && <Chip tone="warn">Draft</Chip>}
                </h1>
                <p className="mt-1.5 max-w-[640px] text-[14px] leading-relaxed text-muted" data-testid="automation-sentence">
                    {automation.builtIn !== null ? automation.builtIn.description : sentenceParts(automation, guardrails).map((part, index) => part.strong ? <b key={index} className="font-medium text-body">{part.text}</b> : part.text)}
                </p>
            </div>
            <div className="flex flex-wrap items-center gap-2">
                {needs.total > 0 && (
                    <button type="button" className="inline-flex h-8 cursor-pointer items-center gap-[7px] rounded-pill bg-accent-soft pl-[9px] pr-3 text-[12.5px] font-semibold text-accent-text transition-colors hover:bg-accent/15" onClick={() => document.getElementById('needs-you')?.scrollIntoView({ behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth', block: 'center' })} data-testid="needs-pill">
                        <span aria-hidden="true" className="ab-ring size-[7px] rounded-full bg-accent" />
                        {needs.label.charAt(0).toUpperCase() + needs.label.slice(1)}
                    </button>
                )}
                <Button icon={<History size={14} />} onClick={onVersions} aria-label={`Versions, now version ${automation.version?.number ?? 1}`} data-testid="versions-button">{automation.version === null ? 'Versions' : `v${automation.version.number}`}</Button>
                {canTry && <Button variant="primary" icon={<Play size={13} />} pending={isTrying} onClick={onTry} data-testid="try-now">Try it now</Button>}
            </div>
        </div>
    );
}
