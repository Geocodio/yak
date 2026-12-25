import { Popover } from '@base-ui/react/popover';
import { Bot, GitBranch, type LucideIcon } from 'lucide-react';
import type { ReactNode } from 'react';

function Kind({ icon: Icon, name, lead, facts }: { icon: LucideIcon; name: string; lead: ReactNode; facts: string[] }) {
    return (
        <div className="rounded-card bg-panel-2 px-3.5 py-3 text-[12.5px] leading-normal text-body">
            <h3 className="flex items-center gap-2 text-[14px] font-semibold">
                <Icon size={16} className="shrink-0 text-muted" aria-hidden />
                {name}
            </h3>
            <p className="my-1.5">{lead}</p>
            <ul className="m-0 list-disc pl-4">
                {facts.map((fact) => (
                    <li key={fact}>{fact}</li>
                ))}
            </ul>
        </div>
    );
}

/** What a subagent is and what a sub-thread is, side by side. */
export function SubagentOrSubThread() {
    return (
        <div className="@container">
            <div className="grid gap-2.5 @md:grid-cols-2" data-testid="subagent-or-sub-thread">
                <Kind icon={Bot} name="Subagent" lead={<>An extra pair of hands <strong className="font-semibold">inside this thread</strong>.</>} facts={['Same branch, same files, same pull request', 'Yak starts it and uses its result', 'Shows here, in Subagents']} />
                <Kind icon={GitBranch} name="Sub-thread" lead={<>A <strong className="font-semibold">thread of its own</strong> under this one.</>} facts={['Usually its own branch, often its own pull request', 'Yak or you start it, and you can talk to it', 'Shows in the thread list, under this thread']} />
            </div>
        </div>
    );
}

/** The question people have at the list, with its answer one click away. */
export function SubagentOrSubThreadLink() {
    return (
        <Popover.Root>
            <Popover.Trigger className="cursor-pointer text-left text-[12px] text-accent-text hover:underline focus-visible:outline-2 focus-visible:outline-accent" data-testid="subagent-explain">
                Subagent or sub-thread?
            </Popover.Trigger>
            <Popover.Portal>
                <Popover.Positioner side="bottom" align="start" sideOffset={8} collisionPadding={12} className="z-50 outline-none">
                    <Popover.Popup className="ui-floating w-[560px] max-w-[calc(100vw-24px)] rounded-card border border-hair bg-panel p-3.5 shadow-overlay outline-none">
                        <Popover.Title className="sr-only">Subagent or sub-thread?</Popover.Title>
                        <SubagentOrSubThread />
                    </Popover.Popup>
                </Popover.Positioner>
            </Popover.Portal>
        </Popover.Root>
    );
}
