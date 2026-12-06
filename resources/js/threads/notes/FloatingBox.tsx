import { useEffect, useLayoutEffect, useRef, useState, type ReactNode } from 'react';
import { createPortal } from 'react-dom';

type Props = {
    /** The element the box hangs from; the box follows it while the page scrolls. */
    anchor: HTMLElement | null;
    placement?: 'above' | 'below';
    onDismiss?: () => void;
    className?: string;
    children: ReactNode;
};

/** A box fixed to the page and placed against an anchor, so a scrolling diff or a clipped card never cuts it off. */
export function FloatingBox({ anchor, placement = 'below', onDismiss, className, children }: Props) {
    const box = useRef<HTMLDivElement>(null);
    const [position, setPosition] = useState<{ top: number; right: number } | null>(null);

    useLayoutEffect(() => {
        if (anchor === null) {
            return;
        }

        const place = (): void => {
            const rect = anchor.getBoundingClientRect();
            const height = box.current?.offsetHeight ?? 0;

            setPosition({ top: placement === 'above' ? Math.max(4, rect.top - height - 4) : rect.bottom + 4, right: Math.max(8, window.innerWidth - rect.right) });
        };

        place();
        window.addEventListener('scroll', place, true);
        window.addEventListener('resize', place);

        return () => {
            window.removeEventListener('scroll', place, true);
            window.removeEventListener('resize', place);
        };
    }, [anchor, placement]);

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
        <div ref={box} className={className ?? 'rounded-card border border-hair bg-panel p-2.5 shadow-overlay'} style={{ position: 'fixed', zIndex: 60, top: position?.top ?? -9999, right: position?.right ?? 0 }}>
            {children}
        </div>,
        document.body,
    );
}
