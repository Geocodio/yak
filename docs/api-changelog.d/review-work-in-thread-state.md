#### A thread waits while Yak works on its review (2026-12-21)

No new fields, so the protocol stays 1.

A thread whose pull request still gets review fixes is in the state `working` with the line "Fixing review feedback", also between two turns, in place of `ready_to_merge` or `review_for_you`. While a review of the fixes or a deep review is due, its state is `checks_running` with the line "Yak reviewing".

A sub-thread in that place has the `state` `checks`, not `ready`, with "Fixing review feedback" or "Yak reviewing" as its `stateText`, and does not count in the board's `readyCount`.

When Yak stopped and left findings open, a thread the person approved is in the state `your_turn` with the line "Review findings open", in place of `ready_to_merge`. A sub-thread there has the `state` `waiting` with the same words.
