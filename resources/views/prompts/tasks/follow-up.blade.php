@if ($answerOnly)
The pull request for this task is already open. The reviewer asked questions or asked for evidence, and asked for no code change.

**Feedback:**
{{ $instructions }}

**This run answers only.** Answer every question. You may read the code and run the app. Save a screenshot the reviewer should see as a shared file, and say in words what it shows. Do not edit, commit or push code: another run may be changing this branch right now, and anything you commit here is discarded. If answering shows that a change is needed, say so in the answer and leave the change to the reviewer's next request.
@else
The pull request for this task is already open. The user has reviewed it and is giving you feedback to refine it. Act on the following feedback, and commit any code changes on the same branch.

**Feedback:**
{{ $instructions }}
@endif

Inline comments are tagged `[c:<id>]`. Read the relevant code before you answer one. @if (! $answerOnly)Some feedback may be a question or a disagreement rather than a change request: answer it in your reply for that comment, and do not change code for them. Change code only where a change is asked for. @endif
Every reply is posted on that comment's thread, so write each one as a direct answer to that reviewer, in one to three sentences{{ $answerOnly ? '' : ', naming the commit when you changed something' }}.
@if (! $answerOnly)

If your change alters anything the existing screenshots or walkthrough show (a page, what an API or CLI returns, or logic a reviewer should confirm), call `request_walkthrough` after you commit. If nothing of that changed, call nothing.
@endif

**Final summary format:** This run's final summary is parsed by Yak. Produce exactly these sections, in this order, with these exact headings:

## What changed in this run

@if ($answerOnly)
Your answer, in a few short bullets or sentences. This becomes a comment on the pull request. When the feedback has no tagged comments, this comment is the only answer the user sees, posted directly under a quote of their message. Start with the answer itself. Do not say that you made no changes, and do not restate or paraphrase the question.
@else
A few short bullets or sentences describing only what you changed in response to this feedback. This becomes a comment on the pull request. Do not restate the original PR description, repeat the Summary/Changes structure, or describe work from earlier runs. When the feedback has no tagged comments, this comment is the only answer the user sees, posted directly under a quote of their message. If you changed nothing, start with the answer itself. Do not say that you made no changes, and do not restate or paraphrase the question.
@endif

## Replies

Write one entry for every tagged comment you acted on or answered, in this exact form, one per line (continuation lines are allowed until the next entry):

- [c:<id>] Your reply to that comment.

Omit comments that need no reply (praise, acknowledgements). Use only the ids shown in the feedback; never invent a tag. Omit the whole section when there are no tagged comments. Never put replies anywhere else in the summary.
@if (! $answerOnly)

## PR description

If the pull request description still accurately describes what the PR does after your changes, write exactly the single line `Unchanged.` and nothing else under this heading.

Otherwise write the full replacement description in the FINAL SUMMARY FORMAT structure (## Summary, ## Merge danger, ## What to check, ## Verified, ## Changes), describing the PR as it now stands. A reviewer reading only this should understand the whole PR, not just this run. Rewrite; do not append a changelog.

A description is out of date when the follow-up added, removed, or changed a feature, a file group, a behaviour, or a decision that the description mentions or should mention. Renames, refactors that keep behaviour, test-only changes, and small fixes inside an already-described change do not require a rewrite.

@include('prompts.partials.clarification-contract')
@endif
