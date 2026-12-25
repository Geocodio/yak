import { cn } from '@geocodio/console-ui';
import type { AnchorHTMLAttributes, ButtonHTMLAttributes, ReactNode } from 'react';

const VARIANT = {
    default: 'border-hair-strong bg-panel text-body hover:bg-panel-2',
    go: 'border-transparent bg-ok text-accent-ink hover:brightness-90',
    danger: 'border-transparent bg-fail text-accent-ink hover:brightness-90',
    primary: 'border-transparent bg-body text-app hover:opacity-90',
    ghost: 'border-transparent bg-transparent text-muted hover:bg-panel-2 hover:text-body',
    accent: 'border-transparent bg-accent-soft text-accent-text hover:bg-accent/20',
    info: 'border-transparent bg-info-soft text-info hover:bg-info/20',
    brand: 'border-transparent bg-brand-soft text-brand hover:bg-brand/20',
    github: 'border-transparent bg-[light-dark(#1f2328,#f0f2f4)] text-[light-dark(#ffffff,#1f2328)] hover:opacity-90',
} as const;

const SIZE = { md: 'h-[30px] gap-1.5 rounded-[6px] px-3 text-[12.5px] max-lg:h-11 max-lg:gap-2 max-lg:rounded-[9px] max-lg:text-[15px]', sm: 'h-6 gap-1.5 rounded-[5px] px-2 text-[11.5px] max-lg:h-10 max-lg:rounded-[8px] max-lg:px-3 max-lg:text-[14px]' } as const;

type Look = { variant?: keyof typeof VARIANT; size?: keyof typeof SIZE };

const BASE = 'inline-flex shrink-0 cursor-pointer items-center justify-center whitespace-nowrap border font-medium no-underline transition-colors duration-150 motion-reduce:transition-none';

/** The buttons of the PR menu and its dialogs: 30 and 24 pixels high, as the boards draw them, and tall enough for a finger below `lg`. */
export function ActionButton({ variant = 'default', size = 'md', className, ...rest }: Look & ButtonHTMLAttributes<HTMLButtonElement>) {
    return <button type="button" {...rest} className={cn(BASE, 'disabled:cursor-not-allowed disabled:opacity-50', VARIANT[variant], SIZE[size], className)} />;
}

export function ActionLink({ variant = 'default', size = 'md', className, ...rest }: Look & AnchorHTMLAttributes<HTMLAnchorElement>) {
    return <a {...rest} className={cn(BASE, VARIANT[variant], SIZE[size], className)} />;
}

const CHIP = {
    fail: 'bg-fail-soft text-fail',
    ok: 'bg-ok-soft text-ok',
    warn: 'bg-warn-soft text-warn',
    muted: 'bg-panel-2 text-muted',
    info: 'bg-info-soft text-info',
} as const;

export function Chip({ tone, children }: { tone: keyof typeof CHIP; children: ReactNode }) {
    return <span className={cn('inline-flex h-[17px] shrink-0 items-center rounded-[5px] px-[5px] text-[10.5px] font-medium', CHIP[tone])}>{children}</span>;
}

/** A spinner that stops for reduced motion; the shape stays readable. */
export function Spinner({ size = 13, className }: { size?: number; className?: string }) {
    return (
        <svg width={size} height={size} viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.6" strokeLinecap="round" aria-hidden className={cn('shrink-0 animate-spin motion-reduce:animate-none', className)}>
            <path d="M21 12a9 9 0 1 1-6.2-8.6" />
        </svg>
    );
}
