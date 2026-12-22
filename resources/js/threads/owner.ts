/** True for a team thread that nobody owns yet: the server lets everybody share it, and the first message or a claim gives it an owner. */
export function isWithoutOwner(thread: { canShare: boolean; isOwner: boolean }): boolean {
    return thread.canShare && !thread.isOwner;
}
