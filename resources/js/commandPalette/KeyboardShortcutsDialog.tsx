import { Dialog, Kbd } from '@geocodio/console-ui';
import { useEffect, useState } from 'react';
import { isMacPlatform } from './platform';
import { BOARD_ROW_KEYS, keycaps, keycapsFor, PALETTE_KEYS, REVIEW_PART_KEYS, SHORTCUTS, type ShortcutId } from './shortcuts';

const isMac = isMacPlatform();

const shortcutIds = Object.keys(SHORTCUTS) as ShortcutId[];
const groups = [...new Set(shortcutIds.map((id) => SHORTCUTS[id].group))];

function Row({ label, keys, testId }: { label: string; keys: string[]; testId?: string }) {
    return (
        <div className="flex items-center justify-between gap-4 py-1.5 text-[13px]" data-testid={testId}>
            <span>{label}</span>
            <Kbd keys={keys} />
        </div>
    );
}

/** Lists every entry of `SHORTCUTS`, then the palette-only keys. Opens on the `yak:open-shortcuts` window event. */
export function KeyboardShortcutsDialog({ hasAsk }: { hasAsk: boolean }) {
    const [open, setOpen] = useState(false);

    useEffect(() => {
        const onOpenRequest = () => setOpen(true);
        window.addEventListener('yak:open-shortcuts', onOpenRequest);

        return () => window.removeEventListener('yak:open-shortcuts', onOpenRequest);
    }, []);

    return (
        <Dialog open={open} onOpenChange={setOpen} title="Keyboard shortcuts" width="w-[46rem]" data-testid="shortcuts-dialog">
            <div className="-mr-2 max-h-[min(72dvh,640px)] gap-x-10 overflow-y-auto pr-2 sm:columns-2">
            {groups.map((group) => (
                <section key={group} className="mb-4 break-inside-avoid">
                    <h3 className="mb-0.5 text-[12px] font-semibold text-muted">{group}</h3>
                    {shortcutIds
                        .filter((id) => SHORTCUTS[id].group === group && (id !== 'askYak' || hasAsk))
                        .map((id) => (
                            <Row key={id} testId={`shortcut-${id}`} label={SHORTCUTS[id].label} keys={keycapsFor(id, isMac)} />
                        ))}
                    {group === 'Board' ? BOARD_ROW_KEYS.map((entry) => <Row key={entry.label} testId="shortcut-openBoardRow" label={entry.label} keys={entry.keys} />) : null}
                    {group === 'Review' ? REVIEW_PART_KEYS.map((entry) => <Row key={entry.label} label={entry.label} keys={keycaps(entry.keys, isMac)} />) : null}
                </section>
            ))}
            <section className="break-inside-avoid">
                <h3 className="mb-0.5 text-[12px] font-semibold text-muted">In the palette</h3>
                {[...PALETTE_KEYS, ...(hasAsk ? [{ keys: [isMac ? '⌘' : 'Ctrl', 'Enter'], label: 'Ask and open the conversation' }] : [])].map((entry) => (
                    <Row key={entry.label} testId={`palette-key-${entry.keys.join('-').toLowerCase()}`} label={entry.label} keys={entry.keys} />
                ))}
            </section>
            </div>
        </Dialog>
    );
}
