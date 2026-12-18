import type { ReactNode } from 'react';

export const Card = ({ children, className = '', ...rest }: { children: ReactNode; className?: string } & React.HTMLAttributes<HTMLDivElement>) => (
    <div className={`rounded-card border border-hair bg-panel shadow-card ${className}`} {...rest}>{children}</div>
);
