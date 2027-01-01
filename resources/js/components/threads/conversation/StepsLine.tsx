import { Check } from 'lucide-react';
import { TerrainMark } from '@/components/terrain/TerrainWait';
import { Fragment, useId, type ReactNode } from 'react';
import { Fold } from '@/components/Fold';
import { Prose } from '@/components/Prose';
import { CurrentStep } from '@/components/activity/CurrentStep';
import { Sheen } from '@/components/activity/Sheen';
import { Elapsed } from '@/components/activity/Elapsed';
import { OpenKeysProvider } from '@/components/activity/openKeys';
import { StepList } from '@/components/activity/StepGroup';
import { stepPrefix } from '@/components/activity/StepDetail';
import { StepRow } from '@/components/activity/StepRow';
import type { ConversationItem } from './conversationItem';
import { FoldLine, turnTime } from './FoldLine';

/** The newest step of a running turn, when its newest member is a tool call. */
const newestStep = (item: ConversationItem) => {
    const newest = item.members?.at(-1);

    return newest?.kind === 'tools' ? newest.steps?.at(-1) : undefined;
};

/** What a running turn does now: the words it writes, the newest step, or that it thinks. */
function LiveWords({ item }: { item: ConversationItem }) {
    const newest = item.members?.at(-1);
    const step = newestStep(item);

    if (item.isWriting) {
        return 'Writing…';
    }
    if (step !== undefined) {
        const prefix = stepPrefix(step);

        return (
            <span className="flex items-baseline font-mono text-[12px]">
                {prefix && <span className="shrink-0 whitespace-pre text-faint">{prefix} </span>}
                <Sheen words={step.label} />
            </span>
        );
    }
    if (newest?.kind === 'edits' && newest.files !== undefined && newest.files.length > 0) {
        return (
            <>
                Edited <span className="font-mono text-[12px]">{newest.files.at(-1)!.split('/').at(-1)}</span>
            </>
        );
    }

    return newest?.kind === 'agent' ? `Asked a subagent: ${newest.text ?? ''}` : 'Thinking…';
}

/**
 * All steps of one turn as one line: what Yak did, how many steps and how long. While the turn runs the line shows the
 * newest step and a clock. It opens to the steps and the short words between them, in order.
 */
export function StepsLine({ item, prefix = '', onToggle, renderMember, children }: { item: ConversationItem; prefix?: string; onToggle: () => void; renderMember: (member: ConversationItem, isLast: boolean) => ReactNode; children?: ReactNode }) {
    const bodyId = useId();
    const members = item.members ?? [];
    const isLive = item.isLive === true;
    const isOpen = item.isOpen === true;
    const stepCount = item.stepCount ?? 0;
    const runningStep = newestStep(item);

    return (
        <div className="min-w-0 @min-[34rem]:ml-9" data-testid="thread-steps" data-live={isLive || undefined} data-open={isOpen}>
            <FoldLine
                isOpen={isOpen}
                onToggle={onToggle}
                bodyId={bodyId}
                testId="thread-steps-toggle"
                icon={isLive ? <span className="mx-0.5 grid size-4 shrink-0 place-items-center" role="img" aria-label="Working"><TerrainMark /></span> : <Check size={16} className="mx-0.5 shrink-0 text-ok" aria-hidden />}
                className={isLive ? 'border border-(--accent-edge) bg-accent-soft hover:bg-accent-soft' : undefined}
                meta={
                    <>
                        {isLive && runningStep?.running === true && runningStep.createdAt !== null && !item.isWriting && (
                            <span className="rounded-pill border border-(--accent-edge) bg-panel px-2 font-mono text-accent-text max-sm:hidden" data-testid="thread-steps-step-clock">
                                running <Elapsed since={runningStep.createdAt} />
                            </span>
                        )}
                        {stepCount > 0 && (
                            <span className="max-sm:sr-only">
                                {stepCount} {stepCount === 1 ? 'step' : 'steps'}
                            </span>
                        )}
                        {isLive ? <Elapsed since={item.at ?? null} /> : item.durationSeconds !== undefined && item.durationSeconds > 0 && <span>{turnTime(item.durationSeconds)}</span>}
                    </>
                }
            >
                {isLive ? <LiveWords item={item} /> : `${prefix}${item.text}`}
            </FoldLine>
            <Fold isOpen={isOpen}>
                {isOpen && (
                    <div id={bodyId} className="mt-1 mb-2 ml-2.5 flex flex-col gap-2.5 border-l border-hair pl-4 *:ml-0!" data-testid="thread-steps-body">
                        <OpenKeysProvider>
                            {members.map((member, index) =>
                                member.kind === 'text' || member.kind === 'thinking' ? (
                                    <div key={member.key} id={`message-${member.key}`} className="rounded-[10px] text-muted" data-testid="thread-steps-words">
                                        {member.html ? <Prose html={member.html} className="text-[13px] text-muted" /> : <p className="text-[13px] leading-relaxed whitespace-pre-wrap wrap-break-word">{member.text}</p>}
                                    </div>
                                ) : member.kind === 'tools' ? (
                                    <StepList key={member.key}>{member.steps?.map((step) => (step.running ? <CurrentStep key={step.key} step={step} /> : <StepRow key={step.key} step={step} />))}</StepList>
                                ) : (
                                    <Fragment key={member.key}>{renderMember(member, index === members.length - 1)}</Fragment>
                                ),
                            )}
                        </OpenKeysProvider>
                        {children}
                    </div>
                )}
            </Fold>
        </div>
    );
}
