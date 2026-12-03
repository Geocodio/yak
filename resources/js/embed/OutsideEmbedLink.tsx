import { Link } from '@inertiajs/react';
import type { ReactNode } from 'react';
import { useEmbed } from './useEmbed';

/**
 * A link to a page outside the app embed. Inside the embed it is a plain anchor, so the app's navigation rule or the
 * bridge's `link` message handles the click; Inertia would swallow it and visit a route the embed session cannot reach.
 */
export function OutsideEmbedLink({ href, ...props }: { href: string; className?: string; children: ReactNode; 'data-testid'?: string }) {
    return useEmbed() === null ? <Link href={href} {...props} /> : <a href={href} {...props} />;
}
