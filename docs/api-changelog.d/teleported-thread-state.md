#### A thread on a computer has its own state (2026-12-25)

A new value in an open field, so the protocol stays 1.

`viewerState` of a `GET threads` row is `teleported` for the person whose computer has the thread, with the name of the computer as its `stateLine`, such as "On Work Mac". Before, it was the state the pull request or the last turn gave, most often `your_turn`. What asks the person for an answer keeps the state `needs_you`. For everybody else the state is `waiting_on_others` with the line "On Jane’s computer", or `review_for_you` when the pull request asks them for a review. A client that does not know the value treats the row as one without a state.
