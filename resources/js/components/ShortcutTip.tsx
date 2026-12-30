import { Kbd } from '@geocodio/console-ui';
import { Fragment, type ReactElement } from 'react';
import { isMacPlatform } from '@/commandPalette/platform';
import { isSequence, keycapsFor, type ShortcutId } from '@/commandPalette/shortcuts';
import { RichTooltip } from '@/components/RichTooltip';

/** What a button does and the keys that do the same: "Go to ideas  G then I". */
export function ShortcutTip({ label, shortcut, side = 'right', children }: { label: string; shortcut?: ShortcutId; side?: 'right' | 'bottom'; children: ReactElement }) {
    const keys = shortcut === undefined ? [] : keycapsFor(shortcut, isMacPlatform());

    return (
        <RichTooltip
            side={side}
            className="flex max-w-none items-center gap-2.5 px-2.5 py-[5px] text-[12.5px] leading-[22px] font-medium whitespace-nowrap text-body has-[kbd]:pr-1.5 [&_kbd]:font-sans"
            content={
                <>
                    <span>{label}</span>
                    {shortcut === undefined ? null : isSequence(shortcut) ? (
                        <span className="flex items-center gap-[5px]">
                            {keys.map((key, index) => (
                                <Fragment key={key}>
                                    {index > 0 && <span className="text-[11px] font-normal text-muted"> then </span>}
                                    <Kbd keys={[key]} />
                                </Fragment>
                            ))}
                        </span>
                    ) : (
                        <Kbd keys={keys} />
                    )}
                </>
            }
        >
            {children}
        </RichTooltip>
    );
}
