export function ticketCountLabel(count: number): string {
    return count === 0 ? 'Linear ticket' : count === 1 ? '1 ticket' : `${count} tickets`;
}

export function stateDotClass(stateType: string | null): string {
    switch (stateType) {
        case 'started':
            return 'bg-warn';
        case 'completed':
            return 'bg-merged';
        case 'canceled':
            return 'bg-faint';
        default:
            return 'border border-idle';
    }
}
