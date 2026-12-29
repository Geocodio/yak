#### A thread waits for the reviewers who are asked (2026-12-28)

No new fields, so the protocol stays 1.

A thread the person approved is in the state `waiting_on_others` with the line "Review by ana" while somebody else is asked to review its pull request, in place of `ready_to_merge`. This also holds when GitHub would let the pull request merge.
