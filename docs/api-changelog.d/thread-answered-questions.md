#### Answered questions and review comment ids (2026-12-02)

Additions, so the protocol stays 1.

Each item of `messages` on `GET threads/{thread}` has a new `answeredQuestions` field: null, or the answers a person gave to Claude's questions, shown as a card in place of the plain text. It is `{questions, note, leftToClaude}`. Each question is `{header, question, options, other, skipped}`, and each option is `{label, description, chosen}`. `other` is the person's own answer when they wrote one, `note` is free text sent with the answers, and `leftToClaude` is true when the person let Claude decide. Retries and messages from before this field existed have `answeredQuestions: null`.

Each comment of a message's `review` has a new `id` field: the GitHub comment id, or null for a comment GitHub gave no id.

Regenerated fixtures: `thread`, `thread-attachments`, `thread-review`.
