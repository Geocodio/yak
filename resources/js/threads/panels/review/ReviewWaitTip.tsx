import { Popover } from '@base-ui/react/popover';
import { Info } from 'lucide-react';
import { useRef, useState } from 'react';
import { TipTitle } from '@/components/RichTooltip';
import type { ReviewStatus } from '@/threads/reviewStatus';

/**
 * Says why new commits wait for their review. Hover, keyboard focus, click or tap opens it: a popover, because a tooltip
 * does not open on a touch screen. It stands clear of the whole bar or header, so it never covers the status it explains.
 */
export function ReviewWaitTip({ status }: { status: ReviewStatus }) {
    const [isOpen, setIsOpen] = useState(false);
    const trigger = useRef<HTMLButtonElement>(null);

    if (status.key !== 'unreviewed_commits' || status.at === null) {
        return null;
    }

    const besideSurface = () => {
        const icon = trigger.current;
        const surface = icon?.closest('[data-status]');

        if (!icon || !surface) {
            return icon;
        }

        return {
            contextElement: icon,
            getBoundingClientRect: () => {
                const { x, width } = icon.getBoundingClientRect();
                const { y, height } = surface.getBoundingClientRect();

                return new DOMRect(x, y, width, height);
            },
        };
    };

    return (
        <Popover.Root open={isOpen} onOpenChange={setIsOpen}>
            <Popover.Trigger
                ref={trigger}
                openOnHover
                delay={150}
                closeDelay={200}
                onFocus={(event) => event.currentTarget.matches(':focus-visible') && setIsOpen(true)}
                onBlur={() => setIsOpen(false)}
                className="relative ml-1.5 inline-flex cursor-help rounded-pill align-[-2px] text-muted after:absolute after:-inset-3.5 hover:text-body"
                aria-label="Why wait?"
            >
                <Info size={13} aria-hidden />
            </Popover.Trigger>
            <Popover.Portal>
                <Popover.Positioner anchor={besideSurface} side="top" sideOffset={8} collisionPadding={12} className="z-50 outline-none">
                    <Popover.Popup initialFocus={false} className="ui-floating w-[280px] max-w-[calc(100vw-24px)] rounded-card border border-hair bg-panel px-3 py-2 text-[12px] leading-[18px] text-muted shadow-overlay outline-none" data-testid="review-wait-tip">
                        <Popover.Title render={<div />}><TipTitle>Why wait?</TipTitle></Popover.Title>
                        <Popover.Description render={<div />}>Yak checks once the thread has been quiet for 10 minutes, so it looks at finished work and not every push. A new push, message or turn restarts the wait.</Popover.Description>
                    </Popover.Popup>
                </Popover.Positioner>
            </Popover.Portal>
        </Popover.Root>
    );
}
