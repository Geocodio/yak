import { cn } from '@geocodio/console-ui';
import { ChevronDown, Columns2, FileText, Globe, MapPin } from 'lucide-react';
import { useState, type KeyboardEvent } from 'react';
import { FloatingBox } from '@/threads/notes/FloatingBox';
import type { OutputTarget } from '@/threads/output/outputTargets';

type Props = {
    targets: OutputTarget[];
    selectedId: string;
    onSelect: (id: string) => void;
    /** Open notes per target id; a count is shown only above zero. */
    openNoteCounts: Record<string, number>;
};

function iconFor(target: OutputTarget) {
    if (target.kind === 'choice') {
        return <Columns2 size={14} aria-hidden />;
    }

    return target.kind === 'file' ? <FileText size={14} aria-hidden /> : <Globe size={14} aria-hidden />;
}

function labelFor(target: OutputTarget): string {
    return target.kind === 'app' ? 'Branch preview' : target.title;
}

function Row({ target, isActive, isSelected, count, onChoose }: { target: OutputTarget; isActive: boolean; isSelected: boolean; count: number; onChoose: () => void }) {
    return (
        <div
            id={`preview-option-${target.id}`}
            role="option"
            aria-selected={isSelected}
            onClick={onChoose}
            data-testid={`preview-target-${target.id}`}
            className={cn('flex cursor-pointer items-center gap-2 rounded-control px-2 py-1.5 text-[13px] text-body', (isActive || isSelected) && 'bg-panel-2', isSelected && 'font-medium')}
        >
            <span className="shrink-0 text-muted">{iconFor(target)}</span>
            <span className="min-w-0 flex-1 truncate">{labelFor(target)}</span>
            {target.host !== null && <span className="shrink-0 text-[11.5px] font-normal text-faint">{target.host}</span>}
            {count > 0 && (
                <span className="inline-flex shrink-0 items-center gap-0.5 text-[11.5px] font-normal text-muted" data-testid="preview-target-notes">
                    <MapPin size={11} aria-hidden />
                    {count}
                </span>
            )}
            {target.kind === 'choice' && <span className="shrink-0 text-[11.5px] font-normal text-muted">Waits for your pick</span>}
            {target.kind === 'file' && <span className="shrink-0 rounded-pill bg-panel-2 px-1.5 py-px text-[11px] font-normal text-muted">Version {target.version}</span>}
        </div>
    );
}

/** The picker of what Preview shows: the running app, a sub-thread's preview, a shared HTML file, or two pages that wait for a pick. */
export function TargetSwitcher({ targets, selectedId, onSelect, openNoteCounts }: Props) {
    const [button, setButton] = useState<HTMLButtonElement | null>(null);
    const [isOpen, setIsOpen] = useState(false);
    const [activeIndex, setActiveIndex] = useState(0);
    const selected = targets.find((target) => target.id === selectedId) ?? targets[0];
    const apps = targets.filter((target) => target.kind === 'app' || target.kind === 'thread');
    const choices = targets.filter((target) => target.kind === 'choice');
    const files = targets.filter((target) => target.kind === 'file');

    const open = (): void => {
        setActiveIndex(Math.max(0, targets.indexOf(selected)));
        setIsOpen(true);
    };

    const choose = (target: OutputTarget): void => {
        onSelect(target.id);
        setIsOpen(false);
        button?.focus();
    };

    const onKeyDown = (event: KeyboardEvent): void => {
        if (event.key === 'ArrowDown') {
            event.preventDefault();
            setActiveIndex((index) => Math.min(targets.length - 1, index + 1));
        } else if (event.key === 'ArrowUp') {
            event.preventDefault();
            setActiveIndex((index) => Math.max(0, index - 1));
        } else if (event.key === 'Enter') {
            event.preventDefault();
            choose(targets[activeIndex]);
        } else if (event.key === 'Escape') {
            event.preventDefault();
            event.stopPropagation();
            setIsOpen(false);
            button?.focus();
        }
    };

    const group = (label: string, members: OutputTarget[]) =>
        members.length === 0 ? null : (
            <div role="group" aria-label={label} className="flex flex-col gap-px">
                <div className="px-2 pb-0.5 pt-1.5 text-[11px] uppercase tracking-wide text-faint">{label}</div>
                {members.map((target) => (
                    <Row key={target.id} target={target} isActive={targets[activeIndex]?.id === target.id} isSelected={target.id === selected.id} count={openNoteCounts[target.id] ?? 0} onChoose={() => choose(target)} />
                ))}
            </div>
        );

    return (
        <>
            <button
                ref={setButton}
                type="button"
                aria-haspopup="listbox"
                aria-expanded={isOpen}
                aria-label={`Preview of ${labelFor(selected)}`}
                onClick={() => (isOpen ? setIsOpen(false) : open())}
                data-testid="preview-target-picker"
                className="inline-flex h-7 max-w-[16rem] min-w-0 cursor-pointer max-sm:h-9 sm:shrink-0 items-center gap-1.5 rounded-control border border-hair bg-panel px-2 text-[12.5px] text-body hover:bg-panel-2"
            >
                <span className="text-muted">{iconFor(selected)}</span>
                <span className="truncate">{labelFor(selected)}</span>
                <ChevronDown size={13} aria-hidden className="shrink-0 text-muted" />
            </button>
            {isOpen && (
                <FloatingBox anchor={button} align="start" onDismiss={() => setIsOpen(false)} className="min-w-[280px] max-w-[min(420px,calc(100vw-16px))] rounded-card border border-hair bg-panel p-1.5 shadow-overlay">
                    <div
                        role="listbox"
                        aria-label="Preview of"
                        aria-activedescendant={`preview-option-${targets[activeIndex]?.id}`}
                        tabIndex={-1}
                        ref={(element) => element?.focus()}
                        onKeyDown={onKeyDown}
                        className="flex flex-col gap-1 outline-none"
                        data-testid="preview-target-menu"
                    >
                        {group('Running app', apps)}
                        {group('Your choice', choices)}
                        {group('Shared files', files)}
                    </div>
                </FloatingBox>
            )}
        </>
    );
}
