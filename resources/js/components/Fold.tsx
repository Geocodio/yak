import { Collapsible } from '@base-ui/react/collapsible';
import { cn } from '@geocodio/console-ui';
import { useRef, type ReactNode, type TransitionEvent } from 'react';

/** A column keeps a gap around the panel, which would come and go in one step: the panel takes it back while it is shut. */
function measureGap(panel: HTMLDivElement | null): void {
    if (panel?.parentElement) {
        const { display, flexDirection, rowGap } = getComputedStyle(panel.parentElement);
        const isColumn = display.includes('grid') || (display.includes('flex') && flexDirection === 'column');
        panel.style.setProperty('--fold-gap', isColumn && rowGap !== 'normal' ? rowGap : '0px');
    }
}

/** A field that takes the focus as the panel opens had no height yet, so the browser could not scroll to where it ends up. */
function showFocusedField({ target, currentTarget, propertyName }: TransitionEvent<HTMLDivElement>): void {
    if (target === currentTarget && propertyName === 'height' && currentTarget.contains(document.activeElement)) {
        document.activeElement?.scrollIntoView({ block: 'nearest' });
    }
}

/**
 * The part that a fold button shows and hides. Its height opens and closes, and it leaves the page once it is shut. A part
 * that is open from the start shows at once. While it closes it takes no clicks or focus and keeps what it showed last,
 * so the caller may stop giving it children: `<Fold isOpen={isOpen}>{isOpen && <Details />}</Fold>`.
 */
export function Fold({ isOpen, id, className, children }: { isOpen: boolean; /** For the `aria-controls` of the button. */ id?: string; className?: string; children: ReactNode }) {
    const lastShown = useRef(children);

    if (isOpen) {
        lastShown.current = children;
    }

    return (
        // Only the panel is drawn, so a shut fold leaves nothing in the layout around it.
        <Collapsible.Root open={isOpen} render={({ children: panel }) => <>{panel}</>}>
            <Collapsible.Panel ref={measureGap} id={id} inert={!isOpen} onTransitionEnd={showFocusedField} className={cn('fold', className)}>
                {lastShown.current}
            </Collapsible.Panel>
        </Collapsible.Root>
    );
}
