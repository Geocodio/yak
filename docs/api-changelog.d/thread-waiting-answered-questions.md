#### Answered questions on waiting messages (2026-12-14)

Additions, so the protocol stays 1.

A message that still waits for Claude now has the `answeredQuestions` field too, with the same shape as on a delivered message. An answer to a question at the end of a reply fills it. In that case each question has an empty `header`, and `canEditText` is false.

Regenerated fixture: `thread-attachments`.
