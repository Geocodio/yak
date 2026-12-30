import { BookOpen } from 'lucide-react';
import type { ReactNode } from 'react';

export function DocsLink({ href, children }: { href: string; children: ReactNode }) {
    return (
        <a href={href} target="_blank" rel="noopener noreferrer" className="inline-flex items-center gap-1 text-[12.5px] text-accent-text hover:underline">
            <BookOpen size={13} aria-hidden /> {children}
        </a>
    );
}
