import { cn } from '@geocodio/console-ui';
import { createContext, useContext, useEffect, useLayoutEffect, useRef, useState, type ReactNode } from 'react';
import { createPortal } from 'react-dom';

/** Where floating boxes are drawn. A modal window sets itself, because it keeps the focus and hides everything outside it. */
export const FloatingBoxContainer = createContext<HTMLElement | null>(null);

type Props = {
    /** The element the box hangs from; the box follows it while the page scrolls. */
    anchor: HTMLElement | null;
    placement?: 'above' | 'below';
    /** `end` lines the box's right edge up with the anchor's; `start` its left edge. */
    align?: 'start' | 'end';
    /** Keeps the box this many pixels inside the anchor's edge it lines up with. */
    inset?: number;
    onDismiss?: () => void;
    /** Changes when the anchor moves without the page scrolling or resizing, so the box is placed again. */
    watch?: string;
    className?: string;
    children: ReactNode;
};

/** A box fixed to the page and placed against an anchor, so a scrolling diff or a clipped card never cuts it off. */
export function FloatingBox({ anchor, placement = 'below', align = 'end', inset = 0, onDismiss, watch, className, children }: Props) {
    const container = useContext(FloatingBoxContainer);
    const box = useRef<HTMLDivElement>(null);
    const [position, setPosition] = useState<{ top: number; right?: number; left?: number } | null>(null);

    useLayoutEffect(() => {
        if (anchor === null) {
            return;
        }

        const place = (): void => {
            const rect = anchor.getBoundingClientRect();
            const height = box.current?.offsetHeight ?? 0;

            setPosition({ top: placement === 'above' ? Math.max(4, rect.top - height - 4) : rect.bottom + 4, ...(align === 'start' ? { left: Math.max(8, rect.left + inset) } : { right: Math.max(8, window.innerWidth - rect.right + inset) }) });
        };

        place();
        window.addEventListener('scroll', place, true);
        window.addEventListener('resize', place);

        return () => {
            window.removeEventListener('scroll', place, true);
            window.removeEventListener('resize', place);
        };
    }, [anchor, placement, align, inset, watch]);

    useEffect(() => {
        if (onDismiss === undefined) {
            return;
        }

        const dismissOutside = (event: PointerEvent): void => {
            const target = event.target as Node;

            if (!box.current?.contains(target) && !anchor?.contains(target)) {
                onDismiss();
            }
        };

        document.addEventListener('pointerdown', dismissOutside);

        return () => document.removeEventListener('pointerdown', dismissOutside);
    }, [anchor, onDismiss]);

    if (anchor === null) {
        return null;
    }

    return createPortal(
        <div ref={box} className={cn(placement === 'above' ? 'floating-enter-up' : 'floating-enter', className ?? 'rounded-card border border-hair bg-panel p-2.5 shadow-overlay')} style={{ position: 'fixed', zIndex: 60, top: position?.top ?? -9999, ...(position?.left === undefined ? { right: position?.right ?? 0 } : { left: position.left }) }}>
            {children}
        </div>,
        container ?? document.body,
    );
}
