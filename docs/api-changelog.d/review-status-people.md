#### Who stands between a pull request and its merge (2026-12-20)

New fields and values only, so the protocol stays 1.

New on `reviewStatus` of `GET threads/{thread}/pull-requests`: `people`, with `approvedBy` (first names, or the login of someone without a Yak account), `isAsked` (a reviewer is requested), `askedAt`, `approvalsNeeded` (what GitHub wants, or `null`), `canAssign`, `replyTo` (the same kind of names, for teammates with a reply of Yak's waiting) and `isDecline` (Yak's reply turns a change down). Outside Yak's finished states it holds empty values.

New blocker `kind` values: `approval` (GitHub wants an approval and nobody is asked), `teammate` now only while a reviewer is asked, `behind`, `github` (GitHub blocks for another reason), `findings` and `checks_running`. A client shows an unknown `kind` as a generic blocker.

The `name` of a `teammate` blocker is now the same kind of name instead of the login. No client of this protocol reads it yet.
