import { Button, Toggle } from '@geocodio/console-ui';
import { History, Play } from 'lucide-react';
import type { AutomationBoardProps } from '@/types/automationBoard';
import { yakFor } from '../herd';
import { HerdYak } from '../HerdYak';
import { sentenceParts, type InspectorKey, type NeedsYou } from './boardModel.ts';
import { Chip, scrollToId } from './parts';

type Props = Pick<AutomationBoardProps, 'automation' | 'guardrails'> & {
    needs: NeedsYou;
    onToggle: (on: boolean) => void;
    isToggling: boolean;
    onTry: () => void;
    isTrying: boolean;
    onVersions: () => void;
    openBox: InspectorKey | null;
    onOpen: (key: InspectorKey) => void;
};

const SENTENCE_BOX: Partial<Record<InspectorKey, string>> = { when: 'when it runs', where: 'where it runs', threads: 'what it may do' };

/** The yak on the job, the name, its on/off switch, the card as the sentence the yak says, and the three things a person does from here: look at versions, try it, answer. */
export function BoardHeader({ automation, guardrails, needs, onToggle, isToggling, onTry, isTrying, onVersions, openBox, onOpen }: Props) {
    const canTry = automation.canEdit && automation.builtIn === null && !automation.isDraft;
    const isPaused = !automation.isActive && !automation.isDraft && automation.pausedReason !== null;
    const state = automation.isActive ? 'On' : isPaused ? 'Paused' : 'Off';
    const yak = automation.isActive || automation.isDraft ? yakFor({ name: automation.name, prompt: automation.prompt, builtIn: automation.builtIn?.key ?? null }) : 'sleep';

    return (
        <div className="flex flex-wrap items-start justify-between gap-x-4 gap-y-3 border-b border-hair bg-linear-to-b from-paper to-paper-deep px-4 pb-4 pt-4 sm:px-5" data-testid="board-header">
            <HerdYak kind={yak} className="-mb-4 -ml-3 -mr-4 h-[136px] w-[120px] self-end max-sm:hidden" />
            <div className="min-w-0 flex-1 basis-80">
                <h1 className="flex flex-wrap items-center gap-x-2.5 gap-y-1 text-[19px] font-semibold tracking-[-0.015em]">
                    <Toggle label={`${automation.name} is ${automation.isActive ? 'on' : 'off'}`} checked={automation.isActive} disabled={!automation.canEdit || isToggling} onCheckedChange={onToggle} data-testid="automation-switch" />
                    <span className={automation.isActive ? 'text-[12.5px] font-medium text-ok' : isPaused ? 'rounded-chip bg-warn-soft px-1.5 py-0.5 text-[12px] font-medium text-warn' : 'text-[12.5px] font-medium text-muted'} data-testid="automation-state">{state}</span>
                    <span className="min-w-0 break-words">{automation.name}</span>
                    {automation.builtIn !== null && <Chip tone="brand">Built in</Chip>}
                    {automation.isPrivate && <Chip tone="mute">Only me</Chip>}
                    {automation.isDraft && <Chip tone="warn">Draft</Chip>}
                </h1>
                <p className="relative mt-3 w-fit max-w-[640px] rounded-2xl bg-panel px-4 py-3 text-[14px] leading-relaxed text-muted shadow-card sm:before:absolute sm:before:-left-1.5 sm:before:top-6 sm:before:size-3.5 sm:before:rotate-45 sm:before:rounded-[3px] sm:before:bg-panel" data-testid="automation-sentence">
                    {automation.builtIn !== null ? automation.builtIn.description : sentenceParts(automation, guardrails).map((part, index) => {
                        if (!part.strong) {
                            return part.text;
                        }
                        const key = part.inspector;
                        // Only a person who can edit gets a way into the panel; for everyone else the phrase is plain bold text.
                        if (key === undefined || !automation.canEdit) {
                            return <b key={index} className="font-medium text-body">{part.text}</b>;
                        }

                        return (
                            <button
                                key={index}
                                type="button"
                                className={`cursor-pointer rounded-sm font-medium text-body underline decoration-dotted decoration-1 underline-offset-[3px] hover:bg-accent-soft focus-visible:outline-2 focus-visible:outline-[var(--accent-edge)] ${openBox === key ? 'bg-accent-soft' : ''}`}
                                aria-label={`${part.text}, edit ${SENTENCE_BOX[key] ?? key}`}
                                aria-pressed={openBox === key}
                                onClick={() => onOpen(key)}
                                data-testid={`sentence-${key}`}
                            >
                                {part.text}
                            </button>
                        );
                    })}
                </p>
            </div>
            <div className="flex flex-wrap items-center gap-2">
                {needs.total > 0 && (
                    <button type="button" className="inline-flex h-8 cursor-pointer items-center gap-[7px] rounded-pill bg-accent-soft pl-[9px] pr-3 text-[12.5px] font-semibold text-accent-text transition-colors hover:bg-accent/15" onClick={() => scrollToId('needs-you', 'center')} data-testid="needs-pill">
                        <span aria-hidden="true" className="ab-ring size-[7px] rounded-full bg-accent" />
                        {needs.label}
                    </button>
                )}
                <Button icon={<History size={14} />} onClick={onVersions} aria-label={`Versions, now version ${automation.version?.number ?? 1}`} data-testid="versions-button">{automation.version === null ? 'Versions' : `v${automation.version.number}`}</Button>
                {canTry && <Button variant={automation.isActive ? 'primary' : 'secondary'} icon={<Play size={13} />} pending={isTrying} onClick={onTry} data-testid="try-now">Try it now</Button>}
            </div>
        </div>
    );
}
