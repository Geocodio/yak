import { PanelLeft } from 'lucide-react';
import { openMobileNav } from '@/components/Sidebar';

/** The button at the left of a thread's header, shown below `lg`; it opens the left navigation drawer. Every other page has the tab bar for that. */
export function MobileNavToggle() {
    return (
        <button
            type="button"
            aria-label="Open navigation"
            onClick={openMobileNav}
            data-testid="mobile-nav-toggle"
            className="absolute left-1 top-2 z-10 [-webkit-tap-highlight-color:transparent] sm:top-1 flex h-11 w-11 items-center justify-center rounded-control text-muted hover:bg-panel-2 lg:hidden"
        >
            <PanelLeft size={18} />
        </button>
    );
}
