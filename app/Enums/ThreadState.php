<?php

namespace App\Enums;

/**
 * Where a thread stands for the person looking at it. Lower priority numbers are more urgent.
 */
enum ThreadState: string
{
    case NeedsYou = 'needs_you';
    case ReviewForYou = 'review_for_you';
    case ReadyToMerge = 'ready_to_merge';
    case YourTurn = 'your_turn';
    case Teleported = 'teleported';
    case Working = 'working';
    case ChecksRunning = 'checks_running';
    case WaitingOnOthers = 'waiting_on_others';
    case Merged = 'merged';
    case Closed = 'closed';

    public function priority(): int
    {
        return match ($this) {
            self::NeedsYou => 1,
            self::ReviewForYou => 2,
            self::ReadyToMerge => 3,
            self::YourTurn => 4,
            self::Teleported => 5,
            self::Working => 6,
            self::ChecksRunning => 7,
            self::WaitingOnOthers => 8,
            self::Merged => 9,
            self::Closed => 10,
        };
    }

    /** The states that sort first in the sidebar. */
    public function isImportant(): bool
    {
        return $this->priority() <= 4;
    }

    /** The states the badge counts: someone is blocked on the viewer. */
    public function countsTowardBadge(): bool
    {
        return $this === self::NeedsYou || $this === self::ReviewForYou;
    }

    /** The states of an open thread that fade after the viewer's dust threshold. */
    public function canCollectDust(): bool
    {
        return in_array($this, [self::YourTurn, self::Working, self::ChecksRunning, self::WaitingOnOthers, self::Merged], true);
    }

    public function label(): string
    {
        return match ($this) {
            self::NeedsYou => 'Needs you',
            self::ReviewForYou => 'Review for you',
            self::ReadyToMerge => 'Ready to merge',
            self::YourTurn => 'Your turn',
            self::Teleported => 'Teleported',
            self::Working => 'Working',
            self::ChecksRunning => 'Checks running',
            self::WaitingOnOthers => 'Waiting on others',
            self::Merged => 'Merged',
            self::Closed => 'Closed',
        };
    }
}
