import { cn } from '@geocodio/console-ui';
import { Globe } from 'lucide-react';

type Props = {
    /** Only the globe, for a narrow row; the name stays for a screen reader. */
    iconOnly?: boolean;
    className?: string;
};

/** Marks a repo that anybody on the internet can read. */
export function PublicRepoBadge({ iconOnly = false, className }: Props) {
    return (
        <span
            className={cn('inline-flex shrink-0 items-center gap-1 rounded-pill bg-public-soft text-[11.5px] font-semibold whitespace-nowrap text-public', iconOnly ? 'size-5 justify-center' : 'px-2 py-px', className)}
            data-testid="public-repo-badge"
            {...(iconOnly ? { role: 'img', 'aria-label': 'Public repo' } : {})}
        >
            <Globe size={11} aria-hidden />
            {!iconOnly && 'Public repo'}
        </span>
    );
}
